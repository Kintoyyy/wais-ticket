<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Pages\Settings\AiSettings;
use App\Filament\Admin\Pages\Settings\BackupSettings;
use App\Filament\Admin\Pages\Settings\EmailSettings;
use App\Filament\Admin\Pages\Settings\GeneralSettings;
use App\Filament\Admin\Pages\Settings\PagerSettings;
use App\Filament\Admin\Pages\Settings\TelegramSettings;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Ai\Assistant;
use App\Services\Backup\BackupRequests;
use App\Services\Mail\InboundMail;
use App\Services\Pager\Pager;
use App\Services\Support\Settings;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class SystemCheck extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-check-badge';

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?int $navigationSort = 10;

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

    /** Shortcuts to the setting that fixes a check. */
    private function goTo(string $name, string $label, string $page): Action
    {
        return Action::make($name)->label($label)->size('sm')->color('gray')->icon('heroicon-m-arrow-right')->iconPosition('after')->url($page::getUrl());
    }

    public function generalSettingsAction(): Action
    {
        return $this->goTo('generalSettings', 'Enter them again', GeneralSettings::class);
    }

    public function emailSettingsAction(): Action
    {
        return $this->goTo('emailSettings', 'Set up email', EmailSettings::class);
    }

    public function telegramSettingsAction(): Action
    {
        return $this->goTo('telegramSettings', 'Set up Telegram', TelegramSettings::class);
    }

    public function pagerSettingsAction(): Action
    {
        return $this->goTo('pagerSettings', 'Pager settings', PagerSettings::class);
    }

    public function aiSettingsAction(): Action
    {
        return $this->goTo('aiSettings', 'Add the API key', AiSettings::class);
    }

    public function backupSettingsAction(): Action
    {
        return $this->goTo('backupSettings', 'Backup settings', BackupSettings::class);
    }

    public function remindPhonesAction(): Action
    {
        return Action::make('remindPhones')->label('Remind them')->size('sm')->icon('heroicon-m-bell')
            ->requiresConfirmation()->modalHeading('Remind them to set up their phone?')
            ->modalDescription(fn () => 'Each gets a message with a link to their profile, where they set up the pager app: '.$this->peopleWithoutPhones()->pluck('name')->implode(', ').'.')
            ->modalSubmitActionLabel('Send reminder')
            ->action(function (): void {
                Notification::send($this->peopleWithoutPhones(), new StaffAlert(
                    'Set up your phone for the pager',
                    'You may be called when a company is down at night. Open your profile and follow the steps under Pager, then send yourself a test.',
                    Filament::getProfileUrl(),
                ));
                FilamentNotification::make()->success()->title('Reminder sent')->send();
            });
    }

    public function seeFailedAction(): Action
    {
        return Action::make('seeFailed')->label('See what failed')->size('sm')->color('gray')->icon('heroicon-m-magnifying-glass')
            ->modalHeading('What failed')->modalWidth('3xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(fn () => view('filament.failed-work', ['jobs' => DB::table('failed_jobs')->latest('failed_at')->limit(50)->get()->map(fn (object $job) => [
                'what' => Str::headline(class_basename(json_decode($job->payload, true)['displayName'] ?? 'Unknown')),
                'when' => Carbon::parse($job->failed_at)->diffForHumans(),
                'why' => Str::limit(strtok($job->exception, "\n"), 300),
            ])]));
    }

    public function retryFailedAction(): Action
    {
        return Action::make('retryFailed')->label('Try them again')->size('sm')->icon('heroicon-m-arrow-path')
            ->requiresConfirmation()->modalHeading('Try the failed work again?')
            ->modalDescription('The emails and alerts that failed are sent again. If whatever stopped them is still wrong, they fail again and stay here.')
            ->action(function (): void {
                Artisan::call('queue:retry', ['id' => ['all']]);
                FilamentNotification::make()->success()->title('Trying them again')->body('Check back in a minute.')->send();
            });
    }

    public function clearFailedAction(): Action
    {
        return Action::make('clearFailed')->label('Clear them')->size('sm')->color('danger')->outlined()->icon('heroicon-m-trash')
            ->requiresConfirmation()->modalHeading('Clear the failed work?')
            ->modalDescription('They are not sent. Use this for ones that no longer matter, such as old alerts.')
            ->modalSubmitActionLabel('Clear')
            ->action(function (): void {
                Artisan::call('queue:flush');
                FilamentNotification::make()->success()->title('Cleared')->send();
            });
    }

    public function backUpNowAction(): Action
    {
        return Action::make('backUpNow')->label('Back up now')->size('sm')->icon('heroicon-m-arrow-down-tray')
            ->requiresConfirmation()->modalHeading('Make a backup now?')->modalDescription('It starts within a minute and runs in the background.')
            ->modalSubmitActionLabel('Back up')
            ->action(function (): void {
                app(BackupRequests::class)->backUp(auth()->user());
                FilamentNotification::make()->success()->title('Backing up within a minute')->body('Settings, Backups shows when it\'s done.')->send();
            });
    }

    /** @return Collection<int, User> */
    private function peopleWithoutPhones(): Collection
    {
        return PagerSettings::people()->filter(fn (User $user) => blank($user->ntfy_topic))->values();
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
        $noPhone = $this->peopleWithoutPhones()->pluck('name')->implode(', ');
        $fresh = fn (?Carbon $at, int $minutes) => $at?->gt(now()->subMinutes($minutes)) ?? false;

        return ['checks' => [
            ['Saved settings', ! $unreadable, $unreadable ? 'Some can\'t be read because APP_KEY changed. Put the old one back, or enter them again: '.implode(', ', $unreadable) : 'Good', ['generalSettings']],
            ['Sending email', $sends, $sends ? 'On' : 'Not set up. New managers and admins cannot verify their address, and companies are not emailed.', ['emailSettings']],
            ['Receiving email', InboundMail::isOn() && $fresh($mail, 10), ! InboundMail::isOn() ? 'Not set up. Emailed problems do not become tickets.' : ($mail ? "Last read {$mail->diffForHumans()}" : 'Not read yet'), ['emailSettings']],
            ['Telegram alerts', filled(config('services.telegram.bot_token')), filled(config('services.telegram.bot_token')) ? 'On. Each person also needs their chat ID.' : 'Not set up. Urgent alerts show only in the panel and by email.', ['telegramSettings']],
            ['Pager', Pager::enabled() && ! $noPhone, match (true) {
                ! Pager::enabled() => 'Not set up. Nothing rings when a company is down at night.',
                (bool) $noPhone => "These phones aren't set up yet: {$noPhone}",
                default => 'On',
            }, Pager::enabled() ? ['remindPhones', 'pagerSettings'] : ['pagerSettings']],
            ['Live messages', $this->isLive(), $this->isLive() ? 'On' : 'Not running. Messages still arrive, but a few seconds late. On the server, run: sudo ./deploy.sh auto-update', []],
            ['AI help', ! config('services.ai.enabled') || Assistant::enabled(), match (true) {
                Assistant::enabled() => 'On',
                (bool) config('services.ai.enabled') => 'Turned on, but the API key is missing',
                default => 'Off. It is optional.',
            }, ['aiSettings']],
            ['Every-minute checks', $fresh($scheduler, 3), $scheduler ? "Last ran {$scheduler->diffForHumans()}" : 'Not running. Late tickets and LibreNMS alerts go unnoticed. On the server, run: sudo ./deploy.sh auto-update', []],
            ['Background work', ! $oldestJob || $oldestJob > now()->subMinutes(5)->timestamp, $oldestJob && $oldestJob <= now()->subMinutes(5)->timestamp ? 'Stuck. Emails and alerts are not going out. On the server, run: sudo ./deploy.sh auto-update' : 'Keeping up', []],
            ['Failed work', $failed === 0, $failed ? "{$failed} ".($failed === 1 ? 'email or alert' : 'emails or alerts').' failed.' : 'None', ['seeFailed', 'retryFailed', 'clearFailed']],
            [...$this->updates(), []],
            ['Backups', $fresh($backup, 60 * 26), $backup ? "Last one {$backup->diffForHumans()}" : 'None yet', ['backUpNow', 'backupSettings']],
            ['Backup password', filled(config('support.backup.password')), filled(config('support.backup.password')) ? 'Backups are locked' : 'Not set. Anyone who gets a backup file can read it.', ['backupSettings']],
            ['Private settings', app()->isProduction() && ! config('app.debug'), app()->isProduction() && ! config('app.debug') ? 'Ready for real use' : 'Running in test mode. Fine here, but not on a public server. Set APP_ENV=production and APP_DEBUG=false in .env on the server.', []],
            ['Secure address', str_starts_with(config('app.url'), 'https://'), config('app.url'), []],
        ]];
    }
}
