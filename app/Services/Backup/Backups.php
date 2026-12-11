<?php

namespace App\Services\Backup;

use App\Services\Support\Updates;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use Throwable;
use ZipArchive;

/**
 * Whole-app backups: the database, every uploaded file, and the key that unlocks saved secrets.
 * One zip each, locked with the backup password when there is one.
 */
class Backups
{
    /** wais-2026-12-11-020000.zip, or wais-2026-12-11-020000-before-restore.zip. */
    public const NAME = '/^wais-(\d{4}-\d{2}-\d{2}-\d{6})(-[a-z-]+)?\.zip$/';

    /** However old they are, so a run of failures can't delete the only good copies. */
    private const ALWAYS_KEEP = 3;

    /** Uploaded files, by their folder name in the zip. */
    private const DISKS = ['private' => 'local', 'public' => 'public'];

    public function folder(): string
    {
        return rtrim((string) config('support.backup.path'), '/');
    }

    /**
     * Newest first.
     *
     * @return list<array{name: string, size: int, made_at: Carbon, locked: bool, label: ?string}>
     */
    public function all(): array
    {
        return collect(File::glob($this->folder().'/wais-*.zip'))
            ->filter(fn (string $path) => preg_match(self::NAME, basename($path)))
            ->map(function (string $path): array {
                preg_match(self::NAME, basename($path), $parts);

                return [
                    'name' => basename($path), 'size' => (int) File::size($path), 'locked' => $this->isLocked($path),
                    'made_at' => Carbon::createFromFormat('Y-m-d-His', $parts[1], 'UTC'),
                    'label' => isset($parts[2]) ? str_replace('-', ' ', ltrim($parts[2], '-')) : null,
                ];
            })
            ->sortByDesc('made_at')->values()->all();
    }

    /** The backup's full path. Only names this app gives its backups are accepted, so no other file can be reached. */
    public function path(string $name): string
    {
        $path = $this->folder().'/'.basename($name);

        if (! preg_match(self::NAME, basename($name)) || ! is_file($path)) {
            throw new BackupException('That backup is not in the backup folder.');
        }

        return $path;
    }

    public function delete(string $name): void
    {
        File::delete($this->path($name));
    }

    /** Saves everything to a new zip, and returns its path. */
    public function create(?string $label = null): string
    {
        $folder = $this->folder();
        File::ensureDirectoryExists($folder, 0700);
        $work = $this->workFolder('backup');

        try {
            $database = $this->dump($work);
            $made = now()->utc();
            $name = fn () => $folder.'/wais-'.$made->format('Y-m-d-His').($label ? '-'.Str::slug($label) : '').'.zip';

            // Two in the same second, such as a backup right before a restore, get the next second's name.
            while (file_exists($name()) || file_exists($name().'.part')) {
                $made->addSecond();
            }

            $target = $name();
            $partial = $target.'.part';
            $password = (string) config('support.backup.password');

            $zip = new ZipArchive;

            if ($zip->open($partial, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new BackupException('Could not write to the backup folder.');
            }

            $files = 0;

            foreach (self::DISKS as $folderName => $disk) {
                $root = $this->root($disk);

                foreach (is_dir($root) ? File::allFiles($root) : [] as $file) {
                    if (! str_contains($file->getRelativePathname(), 'livewire-tmp')) {
                        $this->put($zip, $file->getRealPath(), "files/{$folderName}/".$file->getRelativePathname());
                        $files++;
                    }
                }
            }

            $this->put($zip, $database, basename($database));
            File::put("{$work}/manifest.json", json_encode([
                'app' => 'wais-ticket',
                'made_at' => now()->toIso8601String(),
                'version' => rescue(fn () => app(Updates::class)->current()['short'] ?? null, null, false),
                'database' => basename($database),
                'files' => $files,
                'label' => $label,
                // Only inside a locked backup. With it, a new server can read the saved secrets.
                'app_key' => $password !== '' ? config('app.key') : null,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->put($zip, "{$work}/manifest.json", 'manifest.json');
            $expected = $zip->numFiles;

            if (! $zip->close()) {
                throw new BackupException('The backup could not be finished. Is the disk full?');
            }

            $this->verify($partial, basename($database), $expected, $password);
            chmod($partial, 0600);
            rename($partial, $target);
        } finally {
            File::deleteDirectory($work);
            isset($partial) && File::delete($partial);
        }

        $this->prune();

        return $target;
    }

    /** Whether the password opens this backup. Without one, the backup password in Settings is tried. */
    public function opens(string $name, ?string $password = null): bool
    {
        try {
            $this->open($this->path($name), $password)->close();

            return true;
        } catch (BackupException) {
            return false;
        }
    }

    /**
     * Replaces the database and every uploaded file with the backup's, after saving a copy of how things are now.
     *
     * @param  Closure(string): void|null  $say
     * @return array{safety: ?string, warnings: list<string>}
     */
    public function restore(string $name, ?string $password = null, bool $safetyCopy = true, ?Closure $say = null): array
    {
        $say ??= fn (string $line) => null;
        $zip = $this->open($this->path($name), $password);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true) ?: [];
        $database = $this->databaseEntry($zip);
        $warnings = [];

        $wants = $this->usesSqlite() ? 'database.sqlite' : 'database.sql';

        if ($database !== $wants) {
            $zip->close();

            throw new BackupException($wants === 'database.sql' ? 'This backup is from a SQLite database, and this server uses MySQL.' : 'This backup is from a MySQL database, and this server uses SQLite.');
        }

        $work = $this->workFolder('restore');

        try {
            $say('Opening the backup');
            $entries = $this->safeEntries($zip);

            if (! $zip->extractTo($work, $entries)) {
                throw new BackupException('The backup could not be unpacked. Is the disk full?');
            }

            $zip->close();

            $safety = null;

            if ($safetyCopy) {
                $say('Saving how things are now, in case you need it back');
                $safety = basename($this->create('before restore'));
            }

            $say('Restoring the database');
            $this->loadDatabase("{$work}/{$database}");

            $say('Restoring uploaded files');
            $this->swapFiles($work);

            $say('Bringing the database up to this version');
            Artisan::call('migrate', ['--force' => true]);

            $key = $manifest['app_key'] ?? null;

            if (filled($key) && $key !== config('app.key')) {
                $say('Unlocking saved secrets with this server\'s key');
                $this->reencrypt($key);
            } elseif (blank($key) && ! $this->secretsReadable()) {
                $warnings[] = 'Saved secrets, such as LibreNMS tokens and passwords in Settings, can\'t be read: the backup was made on a server with a different key and carries no key of its own. Enter them again.';
            }

            rescue(fn () => Artisan::call('cache:clear'), report: false);
            rescue(fn () => Artisan::call('queue:restart'), report: false);
        } finally {
            File::deleteDirectory($work);
        }

        return ['safety' => $safety, 'warnings' => $warnings];
    }

    /** Deletes what's older than the setting, but never the newest few. */
    public function prune(): void
    {
        collect($this->all())->slice(self::ALWAYS_KEEP)
            ->filter(fn (array $backup) => $backup['made_at']->lt(now()->subDays((int) config('support.backup.keep_days'))))
            ->each(fn (array $backup) => File::delete($this->folder().'/'.$backup['name']));
    }

    private function isLocked(string $path): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return false;
        }

        $locked = $zip->numFiles > 0 && ($zip->statIndex(0)['encryption_method'] ?? 0) !== ZipArchive::EM_NONE;
        $zip->close();

        return $locked;
    }

    /** Opens it, and checks the password by reading the start of the database. */
    private function open(string $path, ?string $password): ZipArchive
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new BackupException('The file is not a backup, or it is damaged.');
        }

        $database = $this->databaseEntry($zip);
        $zip->setPassword($password ?? (string) config('support.backup.password'));
        $stream = @$zip->getStream($database);
        $start = $stream ? (string) @fread($stream, 16) : '';
        $stream && fclose($stream);

        if (strlen($start) < 16) {
            $zip->close();

            throw new BackupException($this->isLocked($path) ? 'The password does not open this backup.' : 'The database in this backup could not be read.');
        }

        return $zip;
    }

    private function databaseEntry(ZipArchive $zip): string
    {
        foreach (['database.sql', 'database.sqlite'] as $name) {
            if ($zip->locateName($name) !== false) {
                return $name;
            }
        }

        throw new BackupException('The file is not a backup of this app.');
    }

    /**
     * Only what a backup holds, and nothing that could land outside the folder it is unpacked in.
     *
     * @return list<string>
     */
    private function safeEntries(ZipArchive $zip): array
    {
        $entries = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $inFiles = preg_match('#^files/(private|public)/#', $name) && ! str_ends_with($name, '/');

            if (str_contains($name, '..') || str_contains($name, '\\') || str_starts_with($name, '/')) {
                throw new BackupException('The backup holds a file with an unsafe name, so it was not restored.');
            }

            if ($inFiles || in_array($name, ['manifest.json', 'database.sql', 'database.sqlite'], true)) {
                $entries[] = $name;
            }
        }

        return $entries;
    }

    private function loadDatabase(string $file): void
    {
        $connection = DB::connection();

        if ($this->usesSqlite()) {
            $target = $connection->getConfig('database');
            DB::purge();
            File::copy($file, "{$target}.restoring");
            rename("{$target}.restoring", $target);
            DB::reconnect();

            return;
        }

        Schema::dropAllTables();
        $work = dirname($file);
        $options = $this->clientOptions($work);
        $input = fopen($file, 'r');

        try {
            $result = Process::timeout(3600)->input($input)
                ->run(['mysql', "--defaults-extra-file={$options}", '--default-character-set=utf8mb4', (string) $connection->getConfig('database')]);
        } finally {
            fclose($input);
        }

        if ($result->failed()) {
            throw new BackupException('The database could not be loaded: '.Str::limit($result->errorOutput(), 300));
        }

        DB::reconnect();
    }

    /** Moves the backup's files in, and the old ones out, folder by folder. */
    private function swapFiles(string $work): void
    {
        foreach (self::DISKS as $folderName => $disk) {
            $root = $this->root($disk);
            $incoming = "{$work}/files/{$folderName}";
            File::ensureDirectoryExists($incoming);
            $old = "{$root}.old-".Str::random(6);

            if (is_dir($root)) {
                rename($root, $old);
            }

            // The work folder sits beside these folders, so this is a quick move, not a copy.
            rename($incoming, $root);
            File::deleteDirectory($old);
        }
    }

    /** The backup's own key locked these secrets. They are unlocked with it, and locked again with this server's. */
    private function reencrypt(string $oldKey): void
    {
        $old = new Encrypter(base64_decode(Str::after($oldKey, 'base64:')), (string) config('app.cipher'));
        $new = app('encrypter');

        foreach ($this->encryptedColumns() as $table => $columns) {
            $columns = array_values(array_filter($columns, fn (string $column) => Schema::hasColumn($table, $column)));

            if (! $columns || ! Schema::hasColumn($table, 'id')) {
                continue;
            }

            DB::table($table)->select(['id', ...$columns])->orderBy('id')->chunkById(200, function ($rows) use ($table, $columns, $old, $new): void {
                foreach ($rows as $row) {
                    $changes = [];

                    foreach ($columns as $column) {
                        if ($row->{$column} === null) {
                            continue;
                        }

                        try {
                            $changes[$column] = $new->encryptString($old->decryptString($row->{$column}));
                        } catch (DecryptException) {
                            // Already readable here, or unreadable either way.
                        }
                    }

                    if ($changes) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                    }
                }
            });
        }
    }

    /** @return array<string, list<string>> */
    private function encryptedColumns(): array
    {
        $found = [];

        foreach (File::files(app_path('Models')) as $file) {
            $class = 'App\\Models\\'.$file->getFilenameWithoutExtension();

            if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $model = new $class;

            foreach ($model->getCasts() as $column => $cast) {
                if (is_string($cast) && (str_starts_with($cast, 'encrypted') || str_contains($cast, 'AsEncrypted'))) {
                    $found[$model->getTable()][] = $column;
                }
            }
        }

        return $found;
    }

    /** Tries one saved secret with this server's key. */
    private function secretsReadable(): bool
    {
        foreach ($this->encryptedColumns() as $table => $columns) {
            foreach ($columns as $column) {
                $value = rescue(fn () => DB::table($table)->whereNotNull($column)->value($column), null, false);

                if ($value !== null) {
                    try {
                        app('encrypter')->decryptString($value);

                        return true;
                    } catch (DecryptException) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function put(ZipArchive $zip, string $path, string $name): void
    {
        $added = $zip->addFile($path, $name);

        if ($added && filled($password = config('support.backup.password'))) {
            $added = $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }

        if (! $added) {
            throw new BackupException("Could not add {$name} to the backup.");
        }
    }

    private function verify(string $path, string $database, int $expected, string $password): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CHECKCONS) !== true || $zip->numFiles !== $expected) {
            throw new BackupException('The finished backup could not be read back.');
        }

        $zip->setPassword($password);
        $stream = $zip->getStream($database);

        if (! $stream || strlen((string) fread($stream, 16)) < 16) {
            throw new BackupException('The database in the finished backup could not be read back.');
        }

        fclose($stream);
        $zip->close();
    }

    private function dump(string $work): string
    {
        $connection = DB::connection();

        if ($this->usesSqlite()) {
            $connection->statement("VACUUM INTO '{$work}/database.sqlite'");

            return "{$work}/database.sqlite";
        }

        $result = Process::timeout(1800)->run(['mysqldump', '--defaults-extra-file='.$this->clientOptions($work), '--single-transaction', '--quick', '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4', "--result-file={$work}/database.sql", (string) $connection->getConfig('database')]);

        if ($result->failed()) {
            throw new BackupException('mysqldump failed: '.Str::limit($result->errorOutput(), 300));
        }

        return "{$work}/database.sql";
    }

    /** In a file only we can read, so the password never shows in the process list. */
    private function clientOptions(string $work): string
    {
        $config = DB::connection()->getConfig();
        $quote = fn (string $value) => '"'.addcslashes($value, '"\\').'"';
        $options = "{$work}/options.cnf";
        touch($options);
        chmod($options, 0600);
        file_put_contents($options, implode("\n", array_filter([
            '[client]',
            'user='.$quote((string) $config['username']),
            'password='.$quote((string) $config['password']),
            filled($config['unix_socket'] ?? null) ? 'socket='.$quote($config['unix_socket']) : 'host='.$quote((string) $config['host'])."\nport={$config['port']}",
        ]))."\n");

        return $options;
    }

    /** Beside the upload folders, so restored files are moved in, not copied. */
    private function workFolder(string $kind): string
    {
        $work = dirname($this->root('local'))."/{$kind}-".bin2hex(random_bytes(6));
        File::ensureDirectoryExists($work, 0700);

        return $work;
    }

    private function root(string $disk): string
    {
        return rtrim((string) config("filesystems.disks.{$disk}.root"), '/');
    }

    private function usesSqlite(): bool
    {
        return DB::connection()->getDriverName() === 'sqlite';
    }

    /** For callers that want any failure as a message. */
    public static function message(Throwable $e): string
    {
        return $e instanceof BackupException ? $e->getMessage() : 'Something went wrong: '.Str::limit($e->getMessage(), 200);
    }
}
