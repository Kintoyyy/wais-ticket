<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Services\Support\Updates;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Which version is running, and a button to install a newer one from GitHub. */
class VersionAndUpdates extends Page
{
    protected static ?string $cluster = SettingsCluster::class;

    protected static ?string $title = 'Version and updates';

    protected static ?string $slug = 'updates';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path';

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.updates';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = count(app(Updates::class)->available());

        return $count ? (string) $count : null;
    }

    protected function getHeaderActions(): array
    {
        $updates = app(Updates::class);

        return [
            Action::make('check')->label('Check now')->icon('heroicon-m-magnifying-glass')->color('gray')
                ->visible(fn () => $updates->canUpdateHere() && ! $updates->isUpdating())
                ->disabled(fn () => $updates->isChecking())
                ->action(function () use ($updates): void {
                    $updates->requestCheck();
                    Notification::make()->info()->title('Looking on GitHub')->body('It takes a few seconds.')->send();
                }),
            Action::make('update')->label('Update now')->icon('heroicon-m-arrow-down-tray')
                ->visible(fn () => $updates->canUpdateHere() && $updates->available() && ! $updates->isUpdating())
                ->requiresConfirmation()->modalIcon('heroicon-o-arrow-down-tray')
                ->modalHeading('Install the newest version?')
                ->modalDescription('A backup is made first. The app goes offline for about a minute while it restarts, then this page comes back by itself.')
                ->modalSubmitActionLabel('Update now')
                ->action(function () use ($updates): void {
                    $updates->requestUpdate();
                    Notification::make()->success()->title('Updating')->body('The server is installing it now.')->send();
                }),
        ];
    }

    protected function getViewData(): array
    {
        $updates = app(Updates::class);
        $last = Cache::get('update.last');

        return [
            'current' => $updates->current(),
            'available' => $updates->available(),
            'canUpdateHere' => $updates->canUpdateHere(),
            'checkedAt' => $updates->checkedAt(),
            'isLate' => $updates->isLate(),
            'isChecking' => $updates->isChecking(),
            'isUpdating' => $updates->isUpdating(),
            'last' => $last ? [...$last, 'at' => Carbon::createFromTimestamp($last['at'])] : null,
            'zone' => config('app.display_timezone'),
        ];
    }
}
