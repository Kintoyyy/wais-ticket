<?php

namespace App\Console\Commands;

use App\Filament\Admin\Pages\SystemCheck;
use App\Notifications\StaffAlert;
use App\Services\Support\OnCall;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;
use ZipArchive;

class BackupRun extends Command
{
    protected $signature = 'backup:run';

    protected $description = 'Save the database and uploaded files to one zip';

    /** However old they are, so a run of failures can't delete the only good copies. */
    private const ALWAYS_KEEP = 3;

    public function handle(OnCall $onCall): int
    {
        $work = storage_path('app/backup-'.bin2hex(random_bytes(6)));

        try {
            File::ensureDirectoryExists($work, 0700);
            $this->info('Saved '.$this->save($work));
            Cache::forever('backup.ran_at', now()->timestamp);
        } catch (Throwable $e) {
            report($e);
            $this->error($e->getMessage());
            Notification::send($onCall->supervisors(), new StaffAlert('Last night\'s backup failed', 'Check the server log, then run the backup again.', SystemCheck::getUrl(panel: 'admin'), urgent: true));

            return self::FAILURE;
        } finally {
            File::deleteDirectory($work);
        }

        return self::SUCCESS;
    }

    private function save(string $work): string
    {
        $folder = config('support.backup.path');
        File::ensureDirectoryExists($folder, 0700);
        $database = $this->dump($work);
        $target = $folder.'/wais-'.now()->format('Y-m-d-His').'.zip';
        $partial = $target.'.part';

        $zip = new ZipArchive;

        if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not write to the backup folder.');
        }

        $this->put($zip, $database, basename($database));

        foreach (['private', 'public'] as $disk) {
            foreach (is_dir(storage_path("app/{$disk}")) ? File::allFiles(storage_path("app/{$disk}")) : [] as $file) {
                if (! str_contains($file->getRelativePathname(), 'livewire-tmp')) {
                    $this->put($zip, $file->getRealPath(), "files/{$disk}/".$file->getRelativePathname());
                }
            }
        }

        $expected = $zip->numFiles;

        if (! $zip->close()) {
            throw new RuntimeException('The backup could not be finished. Is the disk full?');
        }

        $this->verify($partial, basename($database), $expected);
        chmod($partial, 0600);
        rename($partial, $target);
        $this->prune($folder);

        return $target;
    }

    private function put(ZipArchive $zip, string $path, string $name): void
    {
        $added = $zip->addFile($path, $name);

        if ($added && filled($password = config('support.backup.password'))) {
            $added = $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }

        if (! $added) {
            throw new RuntimeException("Could not add {$name} to the backup.");
        }
    }

    private function verify(string $path, string $database, int $expected): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CHECKCONS) !== true || $zip->numFiles !== $expected) {
            throw new RuntimeException('The finished backup could not be read back.');
        }

        $zip->setPassword((string) config('support.backup.password'));
        $stream = $zip->getStream($database);

        if (! $stream || strlen((string) fread($stream, 16)) < 16) {
            throw new RuntimeException('The database in the finished backup could not be read back.');
        }

        fclose($stream);
        $zip->close();
    }

    private function dump(string $work): string
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'sqlite') {
            $connection->statement("VACUUM INTO '{$work}/database.sqlite'");

            return "{$work}/database.sqlite";
        }

        $config = $connection->getConfig();
        $quote = fn (string $value) => '"'.addcslashes($value, '"\\').'"';
        // In a file only we can read, so the password never shows in the process list.
        $options = "{$work}/options.cnf";
        touch($options);
        chmod($options, 0600);
        file_put_contents($options, implode("\n", array_filter([
            '[client]',
            'user='.$quote((string) $config['username']),
            'password='.$quote((string) $config['password']),
            filled($config['unix_socket'] ?? null) ? 'socket='.$quote($config['unix_socket']) : 'host='.$quote((string) $config['host'])."\nport={$config['port']}",
        ]))."\n");

        $result = Process::timeout(1800)->run(['mysqldump', "--defaults-extra-file={$options}", '--single-transaction', '--quick', '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4', "--result-file={$work}/database.sql", (string) $config['database']]);

        if ($result->failed()) {
            throw new RuntimeException('mysqldump failed: '.str($result->errorOutput())->limit(300));
        }

        return "{$work}/database.sql";
    }

    private function prune(string $folder): void
    {
        collect(File::glob("{$folder}/wais-*.zip"))->sortDesc()->values()->slice(self::ALWAYS_KEEP)
            ->filter(fn (string $path) => File::lastModified($path) < now()->subDays(config('support.backup.keep_days'))->timestamp)
            ->each(fn (string $path) => File::delete($path));
    }
}
