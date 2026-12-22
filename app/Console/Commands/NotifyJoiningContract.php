<?php

namespace App\Console\Commands;

use App\Services\JoiningContractNotices;
use Illuminate\Console\Command;

// Уведомления действующим медиаторам о договоре присоединения и сроке его подписания
class NotifyJoiningContract extends Command
{
    protected $signature = 'joining-contract:notify';

    protected $description = 'Notify mediators who have not signed the joining contract yet';

    public function handle(JoiningContractNotices $notices)
    {
        $this->info('Notifications sent: ' . $notices->send());

        return 0;
    }
}
