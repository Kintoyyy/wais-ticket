<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupRequests;
use Illuminate\Console\Command;

class BackupWork extends Command
{
    protected $signature = 'backup:work';

    protected $description = 'Make or restore the backup someone asked for on the Settings page';

    public function handle(BackupRequests $requests): int
    {
        if ($done = $requests->work()) {
            $this->line($done);
        }

        return self::SUCCESS;
    }
}
