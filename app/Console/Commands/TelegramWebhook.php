<?php

namespace App\Console\Commands;

use App\Services\TelegramBot;
use Illuminate\Console\Command;

// Сообщить Telegram адрес вебхука бота уведомлений. Запускать после смены адреса API или секрета
class TelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook {--delete : Отключить вебхук}';

    protected $description = 'Register the notification bot webhook with Telegram';

    public function handle(TelegramBot $bot)
    {
        if (!config('telegram.token') || !$bot->username()) {
            $this->error('TELEGRAM_TOKEN or TELEGRAM_BOT_USERNAME is empty');

            return 1;
        }

        if ($this->option('delete')) {
            return $this->report($bot->call('deleteWebhook', []));
        }

        $secret = (string) config('telegram.webhook_secret');

        if (!preg_match('/^[A-Za-z0-9_-]{16,256}$/', $secret)) {
            $this->error('TELEGRAM_WEBHOOK_SECRET: 16-256 characters A-Z, a-z, 0-9, _ and -');

            return 1;
        }

        // Публичный адрес API — тот же, что проверяет мониторинг: APP_URL на сервере — localhost
        $url = rtrim((string) config('monitoring.api_url'), '/') . route('telegram.webhook', [], false);

        if (!str_starts_with($url, 'https://')) {
            $this->error("Telegram needs an https address, got $url (MONITOR_API_URL)");

            return 1;
        }

        $result = $bot->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'my_chat_member'],
            'drop_pending_updates' => true,
        ]);

        if ($this->report($result) !== 0) {
            return 1;
        }

        // Подсказка команд в меню бота
        foreach (['ru' => 'Отключить уведомления', 'kk' => 'Хабарландыруларды өшіру'] as $lang => $text) {
            $bot->call('setMyCommands', [
                'commands' => [['command' => 'stop', 'description' => $text]],
            ] + ($lang === 'ru' ? [] : ['language_code' => $lang]));
        }

        $this->info("Webhook: $url");

        return 0;
    }

    private function report(?array $result): int
    {
        if ($result && ($result[1]['ok'] ?? false)) {
            $this->info('Telegram: ' . ($result[1]['description'] ?? 'ok'));

            return 0;
        }

        $this->error('Telegram: ' . ($result ? ($result[1]['description'] ?? 'HTTP ' . $result[0]) : 'not reachable'));

        return 1;
    }
}
