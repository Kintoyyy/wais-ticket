<?php

namespace App\Filament\Admin\Pages;

use App\Notifications\StaffAlert;
use App\Services\Ai\Assistant;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notifications;
use Throwable;

class SystemCheck extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static string|\UnitEnum|null $navigationGroup = 'Settings';

    protected static ?int $navigationSort = 20;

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
                ->action(function (): void {
                    try {
                        Notifications::sendNow(auth()->user(), new StaffAlert('Test from '.config('app.name'), 'If you can read this, email sending works.', url('/admin')), ['mail']);
                        $real = ! in_array(config('mail.default'), ['log', 'array'], true);
                        Notification::make()->title($real ? 'Sent to '.auth()->user()->email : 'Email is not set up yet, so it only went to the log file')->color($real ? 'success' : 'warning')->send();
                    } catch (Throwable $e) {
                        report($e);
                        Notification::make()->danger()->title('The email could not be sent')->body('Check the MAIL_ settings. Details are in the server log.')->persistent()->send();
                    }
                }),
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

    protected function getViewData(): array
    {
        $ago = fn (string $key): ?Carbon => ($at = Cache::get($key)) ? Carbon::createFromTimestamp($at) : null;
        $scheduler = $ago('scheduler.ran_at');
        $backup = $ago('backup.ran_at');
        $mail = $ago('mail.fetched_at');
        $oldestJob = DB::table('jobs')->whereNull('reserved_at')->min('available_at');
        $failed = DB::table('failed_jobs')->count();
        $sends = ! in_array(config('mail.default'), ['log', 'array'], true);
        $receives = filled(config('imap.mailboxes.default.host'));
        $fresh = fn (?Carbon $at, int $minutes) => $at?->gt(now()->subMinutes($minutes)) ?? false;

        return ['checks' => [
            ['Sending email', $sends, $sends ? 'On' : 'Not set up. New managers and admins cannot verify their address, and companies are not emailed.'],
            ['Receiving email', $receives && $fresh($mail, 10), ! $receives ? 'Not set up. Emailed problems do not become tickets.' : ($mail ? "Last read {$mail->diffForHumans()}" : 'Not read yet')],
            ['Telegram alerts', filled(config('services.telegram.bot_token')), filled(config('services.telegram.bot_token')) ? 'On. Each person also needs their chat ID.' : 'Not set up. Urgent alerts show only in the panel and by email.'],
            ['Live messages', $this->isLive(), $this->isLive() ? 'On' : 'Not running. Messages still arrive, but a few seconds late.'],
            ['AI help', ! config('services.anthropic.enabled') || Assistant::enabled(), match (true) {
                Assistant::enabled() => 'On',
                (bool) config('services.anthropic.enabled') => 'Turned on, but ANTHROPIC_API_KEY is missing',
                default => 'Off. It is optional.',
            }],
            ['Every-minute checks', $fresh($scheduler, 3), $scheduler ? "Last ran {$scheduler->diffForHumans()}" : 'Not running. Late tickets and LibreNMS alerts go unnoticed.'],
            ['Background work', ! $oldestJob || $oldestJob > now()->subMinutes(5)->timestamp, $oldestJob && $oldestJob <= now()->subMinutes(5)->timestamp ? 'Stuck. Emails and alerts are not going out.' : 'Keeping up'],
            ['Failed work', $failed === 0, $failed ? "{$failed} emails or alerts failed. Run: php artisan queue:retry all" : 'None'],
            ['Backups', $fresh($backup, 60 * 26), $backup ? "Last one {$backup->diffForHumans()}" : 'None yet'],
            ['Backup password', filled(config('support.backup.password')), filled(config('support.backup.password')) ? 'Backups are locked' : 'Not set. Anyone who gets a backup file can read it.'],
            ['Private settings', app()->isProduction() && ! config('app.debug'), app()->isProduction() && ! config('app.debug') ? 'Ready for real use' : 'Running in test mode. Fine here, but not on a public server.'],
            ['Secure address', str_starts_with(config('app.url'), 'https://'), config('app.url')],
        ]];
    }
}
