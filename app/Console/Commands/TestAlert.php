<?php

namespace App\Console\Commands;

use App\Services\ErrorAlerts;
use Illuminate\Console\Command;

// Проверить настройки бота: отправить пробное сообщение
class TestAlert extends Command
{
    protected $signature = 'alerts:test';

    protected $description = 'Send a test message to the Telegram alerts chat';

    public function handle(ErrorAlerts $alerts)
    {
        if (!$alerts->enabled()) {
            $this->error('Не заданы ALERT_TELEGRAM_TOKEN и ALERT_TELEGRAM_CHAT_ID (после правки .env — config:cache)');
            return 1;
        }

        if (!$alerts->send("✅ Проверка уведомлений E-Mediator\n" . now()->format('d.m.Y H:i'))) {
            $this->error('Telegram не принял сообщение: причина в storage/logs/laravel.log');
            return 1;
        }

        $this->info('Отправлено');
        return 0;
    }
}
