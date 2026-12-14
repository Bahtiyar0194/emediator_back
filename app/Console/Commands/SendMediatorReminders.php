<?php

namespace App\Console\Commands;

use App\Services\MediatorNotifier;
use Illuminate\Console\Command;

// Напоминание медиатору через сутки, если документ всё ещё ждёт его подписи
class SendMediatorReminders extends Command
{
    protected $signature = 'notifications:mediator-reminders';

    protected $description = 'Remind mediators about documents waiting for their signature';

    public function handle(MediatorNotifier $notifier)
    {
        $this->info('Reminders sent: ' . $notifier->sendReminders());

        return 0;
    }
}
