<?php

namespace App\Console\Commands;

use App\Services\Backup\Backups;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

class BackupList extends Command
{
    protected $signature = 'backup:list';

    protected $description = 'List the saved backups, newest first';

    public function handle(Backups $backups): int
    {
        $rows = array_map(fn (array $b) => [
            $b['name'], $b['made_at']->timezone(config('app.display_timezone'))->format('M j, Y g:i A'), Number::fileSize($b['size'], 1), $b['locked'] ? 'yes' : 'no',
        ], $backups->all());

        $rows ? $this->table(['File', 'Made', 'Size', 'Locked'], $rows) : $this->warn('No backups in '.$backups->folder());

        return self::SUCCESS;
    }
}
