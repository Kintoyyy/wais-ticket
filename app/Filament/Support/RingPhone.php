<?php

namespace App\Filament\Support;

use App\Models\User;
use App\Services\Pager\Ntfy;
use App\Services\Pager\Pager;
use App\Services\Pager\PagerException;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;

/** Where each of our team sets up their own phone for urgent tickets. */
class RingPhone
{
    public static function section(): Section
    {
        $isSetUp = fn (): bool => filled(self::user()->ntfy_topic);

        return Section::make('Ring my phone')->icon('heroicon-o-device-phone-mobile')->description('Urgent tickets can ring your phone, even with the browser closed.')->visible(fn () => Pager::enabled())->schema([
            View::make('filament.phone-setup')->visible($isSetUp)->viewData(fn () => ['topic' => self::user()->ntfy_topic, 'link' => Ntfy::link((string) self::user()->ntfy_topic)]),
            Actions::make([
                Action::make('setUpPhone')->label('Set up my phone')->icon('heroicon-m-device-phone-mobile')->hidden($isSetUp)
                    ->action(fn () => self::save(Ntfy::newTopic())),
                Action::make('ringPhone')->label('Ring my phone')->icon('heroicon-m-phone')->visible($isSetUp)->rateLimit(5)
                    ->action(fn () => self::ring()),
                Action::make('renewPhone')->label('Start over')->color('gray')->visible($isSetUp)->requiresConfirmation()
                    ->modalDescription('You get a new name to add in ntfy, and the old one stops working.')
                    ->action(fn () => self::save(Ntfy::newTopic())),
                Action::make('removePhone')->label('Turn off')->color('danger')->link()->visible($isSetUp)->requiresConfirmation()
                    ->modalHeading('Stop ringing your phone?')->modalDescription('Urgent tickets will no longer ring it.')
                    ->action(fn () => self::save(null)),
            ])->key('phone'),
        ]);
    }

    public static function ring(): void
    {
        try {
            app(Ntfy::class)->ring(self::user()->ntfy_topic, 'Test from '.config('app.name'), 'It works. Swipe this away to stop the sound.');
            Notification::make()->success()->title('Your phone should ring now')->body('Swipe the alert away to stop it.')->send();
        } catch (PagerException $e) {
            Notification::make()->danger()->title('Your phone could not be rung')->body(e($e->getMessage()))->persistent()->send();
        }
    }

    private static function save(?string $topic): void
    {
        self::user()->forceFill(['ntfy_topic' => $topic])->save();
    }

    private static function user(): User
    {
        return auth()->user();
    }
}
