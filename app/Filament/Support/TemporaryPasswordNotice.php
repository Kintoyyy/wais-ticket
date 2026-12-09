<?php

namespace App\Filament\Support;

use App\Filament\Admin\Pages\Settings\EmailSettings;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Js;

/** Shows a new temporary password, once, to the person who created it. */
class TemporaryPasswordNotice
{
    public static function send(User $user, string $password, bool $isNew = false): void
    {
        $link = url($user->isStaff() ? '/admin' : '/portal');
        $text = implode("\n", [config('app.name').' sign-in', $link, "Email: {$user->email}", "Temporary password: {$password}"]);
        $also = match (true) {
            $isNew && EmailSettings::isReal(config('mail.default')) => ' We also emailed them an invite, which lets them in without it.',
            $user->isWaitingForVerification() => ' They also need to open the verification link we emailed them.',
            default => '',
        };

        Notification::make()
            ->success()
            ->persistent()
            ->title("Temporary password for {$user->name}")
            ->body('<strong>'.e($password).'</strong><br>Send it to them now, because it will not be shown again. It works for 7 days, and they choose their own when they sign in.'.e($also))
            ->actions([
                Action::make('copy')->label('Copy sign-in details')->button()
                    ->alpineClickHandler('window.navigator.clipboard?.writeText('.Js::from($text).").then(() => new FilamentNotification().title('Copied').success().send())"),
            ])
            ->send();
    }
}
