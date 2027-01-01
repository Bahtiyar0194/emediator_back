<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Уведомления в Telegram: копия уведомлений колокольчика (UserNotifier) тем, кто подключил бота.
 *
 * Подключение: профиль выдаёт одноразовую ссылку t.me/<бот>?start=<код>, человек нажимает
 * «Старт», вебхук (TelegramController) связывает чат с учётной записью.
 *
 * В сообщениях из личных данных — только фамилии и инициалы сторон документа. Ни ИИН,
 * ни названий документов, ни имён заявителей: подробности — на сайте по кнопке «Открыть».
 *
 * Сообщения уходят после ответа пользователю: подписание не ждёт Telegram.
 */
class TelegramNotifier
{
    const LINK_MINUTES = 15;

    // Группы, которые человек может выключить в профиле
    const GROUPS = [
        'documents' => ['created', 'updated', 'signed', 'completed', 'completed_rate', 'your_turn'],
        'mediator' => [
            'contract_notice', 'contract_reminder', 'contract_overdue', 'catalog_invite',
            'application_approved', 'application_returned', 'application_rejected',
        ],
        'payments' => ['order_paid', 'order_cancelled'],
        'team' => ['mediator_left', 'application_new', 'order_new'],
    ];

    const ICONS = [
        'created' => '📄',
        'updated' => '✏️',
        'signed' => '🖊',
        'completed' => '✅',
        'completed_rate' => '✅',
        'your_turn' => '❗',
        'contract_notice' => '📝',
        'contract_reminder' => '⏰',
        'contract_overdue' => '⛔',
        'catalog_invite' => '👥',
        'application_approved' => '✅',
        'application_returned' => '↩️',
        'application_rejected' => '⛔',
        'order_paid' => '✅',
        'order_cancelled' => '✖️',
        'mediator_left' => '👤',
        'application_new' => '📝',
        'order_new' => '🧾',
    ];

    private $bot;

    // Уведомления, ждущие окончания ответа
    private $pending = [];

    private $responseSent = false;

    // Фамилии и инициалы сторон: одно соглашение — один запрос за отправку
    private $partyNames = [];

    public function __construct(TelegramBot $bot)
    {
        $this->bot = $bot;
    }

    /* ---------- Профиль ---------- */

    /**
     * Блок Telegram в профиле: null — бот выключен на сервере.
     * Язык сообщений следует за языком сайта, на котором человек открыл профиль.
     */
    public function forProfile(User $user, string $lang): ?array
    {
        if (!$this->bot->enabled()) {
            return null;
        }

        $link = DB::table('telegram_links')->where('user_id', $user->user_id)->first();

        if ($link && $link->lang !== $lang) {
            DB::table('telegram_links')->where('id', $link->id)->update(['lang' => $lang, 'updated_at' => now()]);
        }

        return [
            'linked' => (bool) $link,
            'account' => $link ? $this->account($link) : null,
            'muted' => $link ? $this->muted($link) : [],
            'groups' => $this->groupsFor($user),
        ];
    }

    /**
     * Подключённый аккаунт Telegram: ['name' => ..., 'username' => ...] или null.
     * Подключённым до появления этих полей имя подтягиваем у Telegram (getChat) один раз;
     * при сбое повторяем не раньше чем через сутки.
     */
    private function account($link): ?array
    {
        if ($link->tg_name === null && $link->tg_username === null && Cache::add('telegram:account:' . $link->id, 1, now()->addDay())) {
            $result = $this->bot->call('getChat', ['chat_id' => $link->chat_id]);

            if ($result && $result[0] === 200 && !empty($result[1]['result'])) {
                $this->rememberAccount($link->chat_id, $result[1]['result']);
                $link = DB::table('telegram_links')->where('id', $link->id)->first();
            }
        }

        if (!$link || ($link->tg_name === null && $link->tg_username === null)) {
            return null;
        }

        return ['name' => $link->tg_name, 'username' => $link->tg_username];
    }

    // Имя и @username из Telegram (поле from сообщения или результат getChat) — для всех учётных записей этого чата
    public function rememberAccount($chatId, array $from): void
    {
        $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
        $username = preg_match('~^\w{1,64}$~', (string) ($from['username'] ?? '')) ? $from['username'] : null;

        DB::table('telegram_links')->where('chat_id', $chatId)->update([
            'tg_name' => $name !== '' ? mb_substr($name, 0, 128) : null,
            'tg_username' => $username,
        ]);
    }

    // Одноразовая ссылка на бота: код живёт LINK_MINUTES минут
    public function linkUrl(int $userId, string $lang): string
    {
        $code = Str::random(32);
        Cache::put($this->codeKey($code), ['user_id' => $userId, 'lang' => $lang], now()->addMinutes(self::LINK_MINUTES));

        return 'https://t.me/' . $this->bot->username() . '?start=' . $code;
    }

    public function setMuted(int $userId, array $groups): void
    {
        $groups = array_values(array_intersect(array_keys(self::GROUPS), $groups));

        DB::table('telegram_links')->where('user_id', $userId)
            ->update(['muted' => $groups ? json_encode($groups) : null, 'updated_at' => now()]);
    }

    // Отключить в профиле: в чат — прощальное сообщение, чтобы человек понимал, почему бот замолчал
    public function unlink(int $userId): void
    {
        $link = DB::table('telegram_links')->where('user_id', $userId)->first();

        if (!$link) {
            return;
        }

        DB::table('telegram_links')->where('id', $link->id)->delete();
        $this->later(fn () => $this->bot->send($link->chat_id, __('telegram.bot.unlinked', [], $link->lang)));
    }

    /* ---------- Вебхук ---------- */

    /**
     * Обновление от Telegram. Возвращает ответ в чат (метод sendMessage в теле ответа вебхука)
     * или null — отвечать не нужно.
     */
    public function handleUpdate(array $update): ?array
    {
        // Человек заблокировал бота — больше не пишем
        $member = $update['my_chat_member'] ?? null;

        if ($member && in_array($member['new_chat_member']['status'] ?? '', ['kicked', 'left'], true)) {
            $this->unlinkChat($member['chat']['id'] ?? 0);

            return null;
        }

        // Нажатие кнопки под сообщением бота (настройки, язык)
        if (isset($update['callback_query'])) {
            $query = $update['callback_query'];

            if (!empty($query['message']['chat']['id']) && !empty($query['from'])) {
                $this->rememberAccount($query['message']['chat']['id'], $query['from']);
            }

            return app(TelegramCommands::class)->callback($update['callback_query']);
        }

        $message = $update['message'] ?? null;

        // Только личные сообщения: в группах бот не работает
        if (!$message || ($message['chat']['type'] ?? '') !== 'private' || empty($message['chat']['id'])) {
            return null;
        }

        $chatId = $message['chat']['id'];
        $text = trim((string) ($message['text'] ?? ''));
        $lang = $this->chatLang($chatId) ?? (str_starts_with((string) ($message['from']['language_code'] ?? ''), 'kk') ? 'kk' : 'ru');

        // Человек мог сменить имя или @username в Telegram — в профиле всегда актуальное
        if (!empty($message['from'])) {
            $this->rememberAccount($chatId, $message['from']);
        }

        if (preg_match('~^/start(?:@\w+)?\s+([A-Za-z0-9]{32})$~', $text, $match)) {
            $linked = $this->link($match[1], $chatId);

            if ($linked && !empty($message['from'])) {
                $this->rememberAccount($chatId, $message['from']);
            }

            if (!$linked) {
                return $this->reply($chatId, 'link_expired', $lang);
            }

            return $this->reply($chatId, $linked['moved'] ? 'linked_moved' : 'linked', $linked['lang']);
        }

        if (preg_match('~^/stop(?:@\w+)?$~', $text)) {
            return $this->reply($chatId, $this->unlinkChat($chatId) ? 'stopped' : 'not_linked', $lang);
        }

        // Остальные команды — только подключённым: бот должен знать, чей это чат
        $link = $this->chatLink($chatId);

        if (!$link) {
            return $this->reply($chatId, 'help', $lang);
        }

        $command = preg_match('~^/(\w+)(?:@\w+)?$~', $text, $match) ? $match[1] : 'help';

        return app(TelegramCommands::class)->handle($chatId, $command, $link);
    }

    // Подключённая к чату учётная запись (последняя, если их несколько)
    public function chatLink($chatId)
    {
        return DB::table('telegram_links as t')
            ->join('users as u', 'u.user_id', '=', 't.user_id')
            ->where('t.chat_id', $chatId)
            ->where('u.status_type_id', 1)
            ->orderByDesc('t.updated_at')
            ->first(['t.id', 't.user_id', 't.chat_id', 't.lang', 't.muted']);
    }

    /* ---------- Отправка ---------- */

    // Новые строки user_notifications (UserNotifier::insert)
    public function queue(array $rows): void
    {
        if (!$rows || !$this->bot->enabled()) {
            return;
        }

        array_push($this->pending, ...$rows);

        if ($this->responseSent || app()->runningInConsole()) {
            $this->flush();
        }
    }

    // Ответ пользователю отправлен: отправить накопленное, дальше — сразу
    public function flush(): void
    {
        $this->responseSent = true;
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $item) {
            try {
                is_callable($item) ? $item() : $this->deliver($item);
            } catch (Throwable $e) {
                Log::warning('Telegram notification failed: ' . class_basename($e));
            }
        }
    }

    // Фамилия и инициалы: «ТЕСТОВ АЙДАР СЕРИКОВИЧ» → «Тестов А. С.»
    public static function shortName(?string $last, ?string $first, ?string $given): string
    {
        $initials = collect([$first, $given])
            ->map(fn ($name) => trim((string) $name))
            ->filter()
            ->map(fn ($name) => mb_strtoupper(mb_substr($name, 0, 1)) . '.')
            ->implode(' ');

        return trim(mb_convert_case(mb_strtolower(trim((string) $last)), MB_CASE_TITLE) . ' ' . $initials);
    }

    /* ---------- Внутреннее ---------- */

    private function deliver(array $row): void
    {
        $link = DB::table('telegram_links as t')
            ->join('users as u', 'u.user_id', '=', 't.user_id')
            ->where('t.user_id', $row['user_id'])
            ->where('u.status_type_id', 1)
            ->first(['t.chat_id', 't.lang', 't.muted']);

        if (!$link || in_array($this->group($row['type']), $this->muted($link), true)) {
            return;
        }

        $message = $this->message($row, $link->lang);

        if (!$message) {
            return;
        }

        [$text, $url] = $message;
        $button = null;

        // Telegram не принимает в кнопке адрес без https (локальный сайт) — тогда ссылка в тексте
        if (str_starts_with($url, 'https://')) {
            $button = ['text' => __($row['type'] === 'completed_rate' ? 'telegram.rate' : 'telegram.open', [], $link->lang), 'url' => $url];
        } else {
            $text .= "\n" . $url;
        }

        if ($this->bot->send($link->chat_id, $text, $button) === 403) {
            $this->unlinkChat($link->chat_id);
        }
    }

    // [текст, адрес на сайте] или null — уведомление уже неактуально
    private function message(array $row, string $lang): ?array
    {
        $content = $this->content($row, $lang);

        if (!$content) {
            return null;
        }

        $lines = [(self::ICONS[$row['type']] ?? '🔔') . ' ' . $content['title']];

        if ($content['text'] !== null) {
            $lines[] = $content['text'];
        }

        return [implode("\n", $lines), $content['url']];
    }

    /**
     * Заголовок, текст (или null) и адрес на сайте для уведомления; null — уже неактуально.
     * Те же тексты уходят и в письма (EmailNotifier)
     */
    public function content(array $row, string $lang): ?array
    {
        $type = $row['type'];

        if (!$this->group($type)) {
            return null;
        }

        $params = [];

        if ($this->group($type) === 'documents') {
            $uuid = DB::table('agreements')->where('agreement_id', $row['agreement_id'] ?? 0)->value('uuid');

            if (!$uuid) {
                return null;
            }

            $params = [
                'document' => __('telegram.document.' . (($row['document'] ?? null) === 'contract' ? 'contract' : 'agreement'), [], $lang),
                'parties' => $this->parties((int) $row['agreement_id'], $row['document'] ?? null) ?: '—',
            ];
        }

        // Срок подписания договора присоединения; договор уже подписан — писать не о чем
        if (in_array($type, ['contract_notice', 'contract_reminder'], true)) {
            $user = User::find($row['user_id']);
            $notice = $user ? app(JoiningContractNotices::class)->forUser($user) : null;

            if (!$notice) {
                return null;
            }

            $params['due'] = \Carbon\Carbon::parse($notice['due'])->format('d.m.Y');
        }

        $text = __("telegram.types.$type.text", $params, $lang);

        return [
            'title' => __("telegram.types.$type.title", [], $lang),
            'text' => $text !== "telegram.types.$type.text" && $text !== '' ? $text : null,
            'url' => $this->url($type, $uuid ?? null),
        ];
    }

    private function url(string $type, ?string $uuid): string
    {
        $paths = [
            'catalog_invite' => '/dashboard/profile?catalog=open',
            'mediator_left' => '/dashboard/users',
            'application_new' => '/dashboard/applications',
            'order_new' => '/dashboard/orders',
            'order_paid' => '/dashboard?signatures=open',
            'order_cancelled' => '/dashboard?signatures=open',
        ];

        if ($uuid) {
            $path = '/dashboard?open=' . $uuid;
        } elseif (str_starts_with($type, 'contract_')) {
            $path = '/dashboard/profile?contract=open';
        } elseif (str_starts_with($type, 'application_') && $type !== 'application_new') {
            $path = '/dashboard/profile';
        } else {
            $path = $paths[$type] ?? '/dashboard';
        }

        return self::site($path);
    }

    // Адрес страницы сайта
    public static function site(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . $path;
    }

    // Стороны документа (без медиатора): договора медиации или соглашения
    public function parties(int $agreementId, ?string $document): string
    {
        $key = $agreementId . ':' . $document;

        if (!isset($this->partyNames[$key])) {
            $contract = DB::table('mediation_contract_parties as p')
                ->join('mediation_contracts as c', 'c.mediation_contract_id', '=', 'p.mediation_contract_id')
                ->join('users as u', 'u.user_id', '=', 'p.user_id')
                ->where('c.agreement_id', $agreementId)->where('p.is_mediator', 0)
                ->orderBy('p.id')->get(['u.last_name', 'u.first_name', 'u.given_name']);

            $agreement = DB::table('agreement_parties as p')
                ->join('users as u', 'u.user_id', '=', 'p.user_id')
                ->where('p.agreement_id', $agreementId)->where('p.is_mediator', 0)
                ->orderBy('p.id')->get(['u.last_name', 'u.first_name', 'u.given_name']);

            $rows = $document === 'contract' ? ($contract->isNotEmpty() ? $contract : $agreement)
                : ($agreement->isNotEmpty() ? $agreement : $contract);

            $this->partyNames[$key] = $rows
                ->map(fn ($row) => self::shortName($row->last_name, $row->first_name, $row->given_name))
                ->filter()->unique()->implode(', ');
        }

        return $this->partyNames[$key];
    }

    private function group(string $type): ?string
    {
        foreach (self::GROUPS as $group => $types) {
            if (in_array($type, $types, true)) {
                return $group;
            }
        }

        return null;
    }

    // Какие группы показать в профиле: только те, что человеку вообще приходят
    public function groupsFor(User $user): array
    {
        $groups = ['documents'];

        if ($user->hasRole('mediator') || DB::table('mediator_applications')->where('user_id', $user->user_id)->exists()) {
            array_push($groups, 'mediator', 'payments');
        }

        if ($user->hasRole('super_admin')) {
            $groups[] = 'team';
        }

        return $groups;
    }

    public function muted($link): array
    {
        return $link->muted ? (json_decode($link->muted, true) ?: []) : [];
    }

    // Код из ссылки: одноразовый. Возвращает язык сообщений и moved — чат забрали у другого
    // аккаунта (один чат — один аккаунт, иначе команды бота путаются); null — код устарел
    private function link(string $code, $chatId): ?array
    {
        $data = Cache::pull($this->codeKey($code));

        if (!$data || !DB::table('users')->where('user_id', $data['user_id'])->where('status_type_id', 1)->exists()) {
            return null;
        }

        $now = now();
        $values = ['chat_id' => $chatId, 'lang' => $data['lang'], 'updated_at' => $now];
        $moved = DB::table('telegram_links')->where('chat_id', $chatId)->where('user_id', '!=', $data['user_id'])->delete() > 0;

        if (DB::table('telegram_links')->where('user_id', $data['user_id'])->exists()) {
            DB::table('telegram_links')->where('user_id', $data['user_id'])->update($values);
        } else {
            DB::table('telegram_links')->insert($values + ['user_id' => $data['user_id'], 'created_at' => $now]);
        }

        return ['lang' => $data['lang'], 'moved' => $moved];
    }

    private function unlinkChat($chatId): int
    {
        return DB::table('telegram_links')->where('chat_id', $chatId)->delete();
    }

    private function chatLang($chatId): ?string
    {
        return DB::table('telegram_links')->where('chat_id', $chatId)->value('lang');
    }

    private function reply($chatId, string $key, string $lang): array
    {
        return ['method' => 'sendMessage', 'chat_id' => $chatId, 'text' => __("telegram.bot.$key", [], $lang)];
    }

    private function later(callable $callback): void
    {
        $this->pending[] = $callback;

        if ($this->responseSent || app()->runningInConsole()) {
            $this->flush();
        }
    }

    private function codeKey(string $code): string
    {
        return 'telegram:link:' . hash('sha256', $code);
    }
}
