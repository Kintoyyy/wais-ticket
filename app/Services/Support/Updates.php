<?php

namespace App\Services\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;

/**
 * Which version is running, and what GitHub has that is newer.
 * deploy.sh writes the files this reads, and runs the update when the app leaves it a note.
 * The app never runs git or deploy.sh itself.
 */
class Updates
{
    /** One line per version, as deploy.sh writes them: commit, date and title, split by tabs. */
    public const FORMAT = '%H%x09%cI%x09%s';

    /** @return array{commit: string, short: string, date: ?Carbon, title: string}|null */
    public function current(): ?array
    {
        $line = $this->read('version');

        // Running from a copy of the code rather than a deployed server.
        if ($line === null && is_dir(base_path('.git'))) {
            $result = Process::path(base_path())->timeout(5)->run(['git', 'log', '-1', '--format='.self::FORMAT]);
            $line = $result->successful() ? trim($result->output()) : null;
        }

        return $line ? $this->version($line) : null;
    }

    /**
     * Newer versions on GitHub, newest first, from the server's last check.
     *
     * @return list<array{commit: string, short: string, date: ?Carbon, title: string}>
     */
    public function available(): array
    {
        $lines = preg_split('/\R/', (string) $this->read('available'), flags: PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(array_map($this->version(...), $lines)));
    }

    /** Whether the server looks for new versions and installs them when asked. Set up with: sudo ./deploy.sh auto-update */
    public function canUpdateHere(): bool
    {
        return is_file($this->path('available'));
    }

    public function checkedAt(): ?Carbon
    {
        return $this->changedAt($this->path('available'));
    }

    /** Whether the server hasn't looked for a while, so the hourly check has stopped. */
    public function isLate(): bool
    {
        return $this->canUpdateHere() && $this->checkedAt()?->lt(now()->subHours(3));
    }

    public function isChecking(): bool
    {
        return $this->isRecent($this->path('check-requested'), 5);
    }

    /** Asked for, or being installed. The server gives up on an update after an hour. */
    public function isUpdating(): bool
    {
        return $this->isRecent(config('services.github.note'), 60) || $this->isRecent($this->path('updating'), 60);
    }

    public function requestCheck(): void
    {
        touch($this->path('check-requested'));
    }

    /** The same note GitHub's webhook leaves. */
    public function requestUpdate(): void
    {
        touch(config('services.github.note'));
    }

    /** @return array{commit: string, short: string, date: ?Carbon, title: string}|null */
    private function version(string $line): ?array
    {
        [$commit, $date, $title] = array_pad(explode("\t", trim($line), 3), 3, '');

        if (! preg_match('/^[0-9a-f]{7,64}$/', $commit)) {
            return null;
        }

        return [
            'commit' => $commit,
            'short' => substr($commit, 0, 7),
            'date' => rescue(fn () => Carbon::parse($date), report: false),
            'title' => $title,
        ];
    }

    private function read(string $file): ?string
    {
        $path = $this->path($file);

        return is_file($path) && is_readable($path) ? file_get_contents($path) : null;
    }

    private function changedAt(string $path): ?Carbon
    {
        clearstatcache(true, $path);

        return is_file($path) ? Carbon::createFromTimestamp(filemtime($path)) : null;
    }

    private function isRecent(string $path, int $minutes): bool
    {
        return $this->changedAt($path)?->gt(now()->subMinutes($minutes)) ?? false;
    }

    private function path(string $file): string
    {
        return config('services.github.updates').'/'.$file;
    }
}
