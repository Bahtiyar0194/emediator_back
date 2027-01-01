<?php

namespace App\Services;

use App\Mail\AccountNotice;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Копии части уведомлений на почту: договор присоединения и начисление подписей.
 * Тексты те же, что в Telegram (TelegramNotifier::content). Очередь медиатора подписать —
 * отдельное письмо, MediatorNotifier.
 *
 * Включается настройкой mail.notifications (MAIL_NOTIFICATIONS), человек выключает письма в профиле.
 * Письма уходят после ответа пользователю; сбой почты пишется в лог и ничему не мешает.
 */
class EmailNotifier
{
    const TYPES = ['contract_notice', 'contract_reminder', 'contract_overdue', 'order_paid'];

    private $pending = [];
    private $responseSent = false;

    public static function enabled(): bool
    {
        return (bool) config('mail.notifications');
    }

    // Строки user_notifications: письма только нужных типов
    public function queue(array $rows): void
    {
        if (!self::enabled()) {
            return;
        }

        $rows = array_values(array_filter($rows, fn ($row) => in_array($row['type'], self::TYPES, true)));

        if (!$rows) {
            return;
        }

        array_push($this->pending, ...$rows);

        if ($this->responseSent || app()->runningInConsole()) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        $this->responseSent = true;
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $row) {
            try {
                $this->deliver($row);
            } catch (Throwable $e) {
                Log::warning('Email notification failed: ' . $e->getMessage(), ['type' => $row['type']]);
            }
        }
    }

    /**
     * Куда и на каком языке писать: ['email', 'locale', 'name'] или null —
     * нет почты, человек заблокирован или выключил письма в профиле
     */
    public static function recipient(int $userId): ?array
    {
        $user = DB::table('users')->where('user_id', $userId)->where('status_type_id', 1)->first();

        if (!$user || !$user->data || !($user->email_notifications ?? true)) {
            return null;
        }

        $email = json_decode(Crypt::decryptString($user->data))->email ?? null;

        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return [
            'email' => $email,
            'locale' => DB::table('languages')->where('lang_id', $user->lang_id)->value('lang_tag') === 'kk' ? 'kk' : 'ru',
            'name' => trim(($user->first_name ?? '') . ' ' . ($user->given_name ?? '')),
        ];
    }

    private function deliver(array $row): void
    {
        $recipient = self::recipient((int) $row['user_id']);

        if (!$recipient) {
            return;
        }

        $content = app(TelegramNotifier::class)->content($row, $recipient['locale']);

        if (!$content) {
            return;
        }

        Mail::to($recipient['email'])->send(new AccountNotice([
            'locale' => $recipient['locale'],
            'type' => $row['type'],
            'title' => $content['title'],
            'text' => $content['text'],
            'name' => $recipient['name'],
            'url' => $content['url'],
        ]));
    }
}
