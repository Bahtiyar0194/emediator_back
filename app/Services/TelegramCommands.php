<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\OperatorDetails;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Команды бота для подключённых чатов (меню слева от поля ввода).
 *
 * Ответ — метод Telegram в теле ответа вебхука. Личных данных в ответах столько же,
 * сколько в уведомлениях: вид документа и фамилии с инициалами сторон.
 */
class TelegramCommands
{
    // Порядок — как в меню бота (команда telegram:webhook)
    const MENU = ['cabinet', 'sign', 'balance', 'settings', 'lang', 'help', 'stop'];

    const SIGN_LIMIT = 10;

    const STATUS_SIGNED = 13;

    private $notifier;

    private $bot;

    public function __construct(TelegramNotifier $notifier, TelegramBot $bot)
    {
        $this->notifier = $notifier;
        $this->bot = $bot;
    }

    // $link — строка telegram_links этого чата
    public function handle($chatId, string $command, $link): array
    {
        $lang = $link->lang;
        $user = User::find($link->user_id);

        switch ($command) {
            case 'cabinet':
                return $this->message($chatId, __('telegram.menu_text.cabinet', [], $lang), [[$this->cabinetButton($lang)]]);
            case 'sign':
                return $this->sign($chatId, $user, $lang);
            case 'balance':
                return $this->balance($chatId, $user, $lang);
            case 'settings':
                return $this->message($chatId, __('telegram.menu_text.settings', [], $lang), $this->settingsKeyboard($link, $user));
            case 'lang':
                return $this->message($chatId, __('telegram.menu_text.lang', [], $lang), $this->langKeyboard());
            default:
                return $this->help($chatId, $lang);
        }
    }

    // Нажатие кнопки: «g:<группа>» — включить или выключить группу, «l:<язык>» — язык сообщений
    public function callback(array $query): ?array
    {
        $chatId = $query['message']['chat']['id'] ?? null;
        $messageId = $query['message']['message_id'] ?? null;
        $data = (string) ($query['data'] ?? '');

        // Кнопка перестаёт «крутиться», как только Telegram получит ответ
        if (!empty($query['id'])) {
            $this->bot->call('answerCallbackQuery', ['callback_query_id' => $query['id']]);
        }

        $link = $chatId ? $this->notifier->chatLink($chatId) : null;

        if (!$link || !$messageId) {
            return null;
        }

        if (preg_match('/^g:(\w+)$/', $data, $match)) {
            $user = User::find($link->user_id);

            if (!$user || !in_array($match[1], $this->notifier->groupsFor($user), true)) {
                return null;
            }

            $muted = $this->notifier->muted($link);
            $muted = in_array($match[1], $muted, true) ? array_diff($muted, [$match[1]]) : array_merge($muted, [$match[1]]);
            $this->notifier->setMuted((int) $link->user_id, $muted);

            return [
                'method' => 'editMessageReplyMarkup',
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'reply_markup' => ['inline_keyboard' => $this->settingsKeyboard($this->notifier->chatLink($chatId), $user)],
            ];
        }

        if (preg_match('/^l:(ru|kk)$/', $data, $match)) {
            // Все учётные записи этого чата: сообщения в один чат — на одном языке
            DB::table('telegram_links')->where('chat_id', $chatId)->update(['lang' => $match[1], 'updated_at' => now()]);

            return [
                'method' => 'editMessageText',
                'chat_id' => $chatId,
                'message_id' => $messageId,
                'text' => __('telegram.menu_text.lang_done', [], $match[1]),
            ];
        }

        return null;
    }

    /* ---------- Команды ---------- */

    private function sign($chatId, ?User $user, string $lang): array
    {
        $documents = $user ? $this->awaiting((int) $user->user_id) : [];

        if (!$documents) {
            return $this->message($chatId, __('telegram.menu_text.sign_none', [], $lang), [[$this->cabinetButton($lang)]]);
        }

        $lines = [__('telegram.menu_text.sign_title', ['count' => count($documents)], $lang)];
        $buttons = [];

        foreach (array_slice($documents, 0, self::SIGN_LIMIT) as $i => $document) {
            $number = $i + 1;
            $lines[] = __('telegram.menu_text.sign_item', [
                'n' => $number,
                'document' => __('telegram.document.' . $document['mode'], [], $lang),
                'parties' => $this->notifier->parties($document['agreement_id'], $document['mode']) ?: '—',
            ], $lang);
            $buttons[] = ['text' => __('telegram.menu_text.open_n', ['n' => $number], $lang), 'url' => TelegramNotifier::site('/dashboard?open=' . $document['uuid'])];
        }

        if (count($documents) > self::SIGN_LIMIT) {
            $lines[] = __('telegram.menu_text.sign_more', ['limit' => self::SIGN_LIMIT], $lang);
        }

        // Кнопки по три в ряд
        return $this->message($chatId, implode("\n", $lines), array_chunk($buttons, 3));
    }

    private function balance($chatId, ?User $user, string $lang): array
    {
        $balance = app(SignatureBalance::class);

        if (!$user || !$balance->isPayer($user)) {
            return $this->message($chatId, __('telegram.menu_text.balance_free', [], $lang), [[$this->cabinetButton($lang)]]);
        }

        $count = $balance->balance((int) $user->user_id);
        $open = $balance->openAgreements((int) $user->user_id);
        $text = __('telegram.menu_text.balance', ['balance' => $count, 'open' => $open], $lang);

        if ($count < $open) {
            $text .= "\n\n" . __('telegram.menu_text.balance_low', [], $lang);
        }

        return $this->message($chatId, $text, [[
            ['text' => __('telegram.menu_text.top_up', [], $lang), 'url' => TelegramNotifier::site('/dashboard?signatures=open')],
        ]]);
    }

    private function help($chatId, string $lang): array
    {
        $text = __('telegram.menu_text.help', [], $lang);
        $contacts = OperatorDetails::current();
        $phone = $contacts ? $contacts->forSite()['phone_format'] : null;

        if ($contacts && ($phone || $contacts->email)) {
            $text .= "\n\n" . __('telegram.menu_text.support', [], $lang) . ' ' . implode(', ', array_filter([$phone, $contacts->email]));
        }

        return $this->message($chatId, $text, [[$this->cabinetButton($lang)]]);
    }

    /* ---------- Внутреннее ---------- */

    /**
     * Документы, которые сейчас ждут подписи человека (сам или как представитель стороны).
     * Медиатор подписывает последним: пока стороны не подписали, документ в его список не попадает.
     */
    private function awaiting(int $userId): array
    {
        $contract = DB::table('mediation_contract_parties as p')
            ->join('mediation_contracts as c', 'c.mediation_contract_id', '=', 'p.mediation_contract_id')
            ->join('agreements as a', 'a.agreement_id', '=', 'c.agreement_id')
            ->whereRaw('COALESCE(p.representative_id, p.user_id) = ?', [$userId])
            ->whereNull('p.sigex_sign_id')
            ->where('c.status_type_id', '<>', self::STATUS_SIGNED)
            ->selectRaw("a.agreement_id, a.uuid, a.created_at, p.is_mediator, 'contract' as mode");

        $rows = DB::table('agreement_parties as p')
            ->join('agreements as a', 'a.agreement_id', '=', 'p.agreement_id')
            ->whereRaw('COALESCE(p.representative_id, p.user_id) = ?', [$userId])
            ->whereNull('p.sigex_sign_id')
            ->where('a.status_type_id', '<>', self::STATUS_SIGNED)
            ->selectRaw("a.agreement_id, a.uuid, a.created_at, p.is_mediator, 'agreement' as mode")
            ->unionAll($contract)
            ->get()
            ->unique(fn ($row) => $row->agreement_id . ':' . $row->mode)
            ->sortByDesc('created_at');

        $service = app(AgreementService::class);
        $documents = [];

        foreach ($rows as $row) {
            if ((int) $row->is_mediator === 1 && $service->mediatorMustWait($userId, Agreement::find($row->agreement_id), $row->mode)) {
                continue;
            }

            $documents[] = ['agreement_id' => (int) $row->agreement_id, 'uuid' => $row->uuid, 'mode' => $row->mode];
        }

        return $documents;
    }

    private function settingsKeyboard($link, ?User $user): array
    {
        $muted = $this->notifier->muted($link);

        return array_map(fn ($group) => [[
            'text' => (in_array($group, $muted, true) ? '⬜ ' : '✅ ') . __("telegram.groups.$group", [], $link->lang),
            'callback_data' => "g:$group",
        ]], $user ? $this->notifier->groupsFor($user) : []);
    }

    private function langKeyboard(): array
    {
        return [[
            ['text' => 'Русский', 'callback_data' => 'l:ru'],
            ['text' => 'Қазақша', 'callback_data' => 'l:kk'],
        ]];
    }

    private function cabinetButton(string $lang): array
    {
        return ['text' => __('telegram.menu.cabinet', [], $lang), 'url' => TelegramNotifier::site('/dashboard')];
    }

    // Сообщение с кнопками. Адрес без https (локальный сайт) Telegram в кнопке не примет — тогда без кнопок
    private function message($chatId, string $text, array $keyboard = []): array
    {
        $reply = ['method' => 'sendMessage', 'chat_id' => $chatId, 'text' => $text, 'link_preview_options' => ['is_disabled' => true]];

        if ($keyboard && str_starts_with(TelegramNotifier::site(''), 'https://')) {
            $reply['reply_markup'] = ['inline_keyboard' => $keyboard];
        }

        return $reply;
    }
}
