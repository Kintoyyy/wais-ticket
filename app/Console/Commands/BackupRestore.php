<?php

namespace App\Console\Commands;

use App\Services\Backup\Backups;
use Illuminate\Console\Command;
use Throwable;

class BackupRestore extends Command
{
    protected $signature = 'backup:restore {name : The file name, from backup:list}
        {--password= : The backup\'s password, if not the one in Settings}
        {--no-safety-copy : Don\'t back up how things are now first}
        {--force : Don\'t ask before replacing everything}';

    protected $description = 'Replace the database and uploaded files with a backup';

    public function handle(Backups $backups): int
    {
        $name = basename($this->argument('name'));
        $password = $this->option('password');

        try {
            $backups->path($name);

            if ($password === null && ! $backups->opens($name) && $this->input->isInteractive()) {
                $password = $this->secret('The backup password in Settings does not open it. Its password');
            }

            if (! $backups->opens($name, $password)) {
                $this->error('The password does not open this backup.');

                return self::FAILURE;
            }

            if (! $this->option('force') && ! $this->confirm("Replace every ticket, company, person, setting and file with {$name}?")) {
                return self::FAILURE;
            }

            $result = $backups->restore($name, $password, ! $this->option('no-safety-copy'), fn (string $line) => $this->line("== {$line}"));
        } catch (Throwable $e) {
            report($e);
            $this->error(Backups::message($e));

            return self::FAILURE;
        }

        $this->info("Restored {$name}.");
        $result['safety'] && $this->line("How things were before is saved as {$result['safety']}.");
        array_map(fn (string $warning) => $this->warn($warning), $result['warnings']);

        return self::SUCCESS;
    }
}
