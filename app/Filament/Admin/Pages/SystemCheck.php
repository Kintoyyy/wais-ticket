<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Pages\Settings\EmailSettings;
use App\Filament\Admin\Pages\Settings\PagerSettings;
use App\Models\User;
use App\Services\Ai\Assistant;
use App\Services\Pager\Pager;
use App\Services\Support\Settings;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SystemCheck extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 8;

    protected static ?string $slug = 'system-check';

    protected string $view = 'filament.system-check';

    protected ?string $subheading = 'What is working, and what still needs setting up.';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('email')->label('Send me a test email')->icon('heroicon-m-envelope')->color('gray')
                ->action(fn () => EmailSettings::sendTest(auth()->user())),
        ];
    }

    private function isLive(): bool
    {
        $options = config('broadcasting.connections.reverb.options');

        if (config('broadcasting.default') !== 'reverb' || ! $socket = @fsockopen($options['host'], (int) $options['port'], timeout: 1)) {
            return false;
        }

        fclose($socket);

        return true;
    }

    /** @return array{string, bool, string} */
    private function updates(): array
    {
        $last = Cache::get('update.last');
        $when = $last ? Carbon::createFromTimestamp($last['at'])->diffForHumans() : null;
        $note = config('services.github.note');
        $isStuck = is_file($note) && filemtime($note) < now()->subMinutes(30)->timestamp;

        return ['Updates', ! $isStuck && ($last['worked'] ?? true), match (true) {
            $isStuck => 'GitHub has new code, but the server isn\'t installing it. Run: sudo ./deploy.sh auto-update',
            $last && ! $last['worked'] => "The newest version could not be installed {$when}. Run deploy.sh on the server to see why.",
            (bool) $last => "Last updated {$when} (version {$last['version']})",
            filled(config('services.github.webhook_secret')) => 'On. Nothing new yet.',
            default => 'Not automatic. It is optional.',
        }];
    }

    protected function getViewData(): array
    {
        $ago = fn (string $key): ?Carbon => ($at = Cache::get($key)) ? Carbon::createFromTimestamp($at) : null;
        $scheduler = $ago('scheduler.ran_at');
        $backup = $ago('backup.ran_at');
        $mail = $ago('mail.fetched_at');
        $oldestJob = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
        $failed = DB::table('failed_jobs')->count();
        $sends = EmailSettings::isReal(config('mail.default'));
        $unreadable = app(Settings::class)->unreadable();
        $noPhone = PagerSettings::people()->filter(fn (User $user) => blank($user->ntfy_topic))->pluck('name')->implode(', ');
        $receives = filled(config('imap.mailboxes.default.host'));
        $fresh = fn (?Carbon $at, int $minutes) => $at?->gt(now()->subMinutes($minutes)) ?? false;

        return ['checks' => [
            ['Saved settings', ! $unreadable, $unreadable ? 'Some can\'t be read because APP_KEY changed. Put the old one back, or enter them again: '.implode(', ', $unreadable) : 'Good'],
            ['Sending email', $sends, $sends ? 'On' : 'Not set up. New managers and admins cannot verify their address, and companies are not emailed.'],
            ['Receiving email', $receives && $fresh($mail, 10), ! $receives ? 'Not set up. Emailed problems do not become tickets.' : ($mail ? "Last read {$mail->diffForHumans()}" : 'Not read yet')],
            ['Telegram alerts', filled(config('services.telegram.bot_token')), filled(config('services.telegram.bot_token')) ? 'On. Each person also needs their chat ID.' : 'Not set up. Urgent alerts show only in the panel and by email.'],
            ['Pager', Pager::enabled() && ! $noPhone, match (true) {
                ! Pager::enabled() => 'Not set up. Nothing rings when a company is down at night.',
                (bool) $noPhone => "These phones aren't set up yet: {$noPhone}",
                default => 'On',
            }],
            ['Live messages', $this->isLive(), $this->isLive() ? 'On' : 'Not running. Messages still arrive, but a few seconds late.'],
            ['AI help', ! config('services.ai.enabled') || Assistant::enabled(), match (true) {
                Assistant::enabled() => 'On',
                (bool) config('services.ai.enabled') => 'Turned on, but the API key is missing',
                default => 'Off. It is optional.',
            }],
            ['Every-minute checks', $fresh($scheduler, 3), $scheduler ? "Last ran {$scheduler->diffForHumans()}" : 'Not running. Late tickets and LibreNMS alerts go unnoticed.'],
            ['Background work', ! $oldestJob || $oldestJob > now()->subMinutes(5)->timestamp, $oldestJob && $oldestJob <= now()->subMinutes(5)->timestamp ? 'Stuck. Emails and alerts are not going out.' : 'Keeping up'],
            ['Failed work', $failed === 0, $failed ? "{$failed} emails or alerts failed. Run: php artisan queue:retry all" : 'None'],
            $this->updates(),
            ['Backups', $fresh($backup, 60 * 26), $backup ? "Last one {$backup->diffForHumans()}" : 'None yet'],
            ['Backup password', filled(config('support.backup.password')), filled(config('support.backup.password')) ? 'Backups are locked' : 'Not set. Anyone who gets a backup file can read it.'],
            ['Private settings', app()->isProduction() && ! config('app.debug'), app()->isProduction() && ! config('app.debug') ? 'Ready for real use' : 'Running in test mode. Fine here, but not on a public server.'],
            ['Secure address', str_starts_with(config('app.url'), 'https://'), config('app.url')],
        ]];
    }
}
