<?php

namespace App\Services\Backup;

use App\Models\User;
use App\Services\Audit\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Backups and restores asked for on the Settings page. The scheduler does them within a minute,
 * so a big one is never cut off by a web page's time limit.
 */
class BackupRequests
{
    private const REQUEST = 'backup.request';

    private const STATUS = 'backup.status';

    public function __construct(private Backups $backups) {}

    public function backUp(User $by): void
    {
        $this->ask(['kind' => 'backup', 'by' => $by->id, 'by_name' => $by->name]);
    }

    public function restore(string $name, ?string $password, User $by): void
    {
        $this->backups->path($name);
        $this->ask(['kind' => 'restore', 'name' => $name, 'password' => filled($password) ? Crypt::encryptString($password) : null, 'by' => $by->id, 'by_name' => $by->name]);
    }

    /**
     * What is waiting, running, or last finished.
     *
     * @return array{state: string, kind: string, name: ?string, at: Carbon, message: ?string, by_name: ?string}|null
     */
    public function status(): ?array
    {
        $status = Cache::get(self::STATUS);

        return $status ? [...$status, 'at' => Carbon::parse($status['at'])] : null;
    }

    public function isBusy(): bool
    {
        return in_array($this->status()['state'] ?? null, ['waiting', 'running'], true)
            && $this->status()['at']->gt(now()->subHours(3));
    }

    /** Does what was asked, if anything. Run by the scheduler. */
    public function work(): ?string
    {
        $request = Cache::pull(self::REQUEST);

        if (! $request) {
            return null;
        }

        $this->say('running', $request);

        try {
            if ($request['kind'] === 'backup') {
                $name = basename($this->backups->create());
                Cache::forever('backup.ran_at', now()->timestamp);
                $this->say('done', [...$request, 'name' => $name], "Saved {$name}.");
                app(Audit::class)->record('made a backup', user: User::find($request['by']), label: $name);

                return "Saved {$name}";
            }

            $password = filled($request['password']) ? Crypt::decryptString($request['password']) : null;
            $result = $this->backups->restore($request['name'], $password);
            $message = "Restored {$request['name']}.".($result['safety'] ? " How things were before is saved as {$result['safety']}." : '').' '.implode(' ', $result['warnings']);
            $this->say('done', $request, trim($message));
            // The person may not exist in the restored copy, so they are named in the note.
            app(Audit::class)->record('restored a backup', label: $request['name'], note: "By {$request['by_name']}. ".trim($message), user: User::find($request['by']));

            return $message;
        } catch (Throwable $e) {
            report($e);
            $this->say('failed', $request, Backups::message($e));

            return 'Failed: '.Backups::message($e);
        }
    }

    /** @param array<string, mixed> $request */
    private function ask(array $request): void
    {
        Cache::put(self::REQUEST, $request, now()->addHours(3));
        $this->say('waiting', $request);
    }

    /** @param array<string, mixed> $request */
    private function say(string $state, array $request, ?string $message = null): void
    {
        Cache::forever(self::STATUS, [
            'state' => $state, 'kind' => $request['kind'], 'name' => $request['name'] ?? null,
            'at' => now()->toIso8601String(), 'message' => $message, 'by_name' => $request['by_name'] ?? null,
        ]);
    }
}
