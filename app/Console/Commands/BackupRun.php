<?php

namespace App\Console\Commands;

use App\Filament\Admin\Pages\SystemCheck;
use App\Notifications\StaffAlert;
use App\Services\Backup\Backups;
use App\Services\Support\OnCall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Throwable;

class BackupRun extends Command
{
    protected $signature = 'backup:run {--label= : Added to the file name, such as "before update"}';

    protected $description = 'Save the database, uploaded files and the key for saved secrets to one zip';

    public function handle(Backups $backups, OnCall $onCall): int
    {
        try {
            $this->info('Saved '.$backups->create($this->option('label') ?: null));
            Cache::forever('backup.ran_at', now()->timestamp);
        } catch (Throwable $e) {
            report($e);
            $this->error(Backups::message($e));
            Notification::send($onCall->supervisors(), new StaffAlert('Last night\'s backup failed', 'Check the server log, then run the backup again.', SystemCheck::getUrl(panel: 'admin'), urgent: true));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
