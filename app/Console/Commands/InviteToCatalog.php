<?php

namespace App\Console\Commands;

use App\Services\MediatorCatalog;
use Illuminate\Console\Command;

// Приглашение в каталог медиаторам, у которых выполнено всё, кроме согласия
class InviteToCatalog extends Command
{
    protected $signature = 'catalog:invite';

    protected $description = 'Notify mediators who meet every catalog condition except consent';

    public function handle(MediatorCatalog $catalog)
    {
        $this->info('Invitations sent: ' . $catalog->invite());

        return 0;
    }
}
