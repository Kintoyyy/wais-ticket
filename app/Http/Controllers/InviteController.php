<?php

namespace App\Http\Controllers;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/** The link in an invite. It works until they choose a password, and opening it shows that the address is theirs. */
class InviteController
{
    public function __invoke(Request $request, User $user, string $code): RedirectResponse
    {
        $panel = Filament::getPanel($user->isStaff() ? 'admin' : 'portal');

        if (! $request->hasValidRelativeSignature() || ! hash_equals($user->inviteCode(), $code) || ! $user->canBeInvited()) {
            Notification::make()->warning()->persistent()->title('This invite no longer works')
                ->body('If you have a password, sign in. Otherwise, ask whoever added you for a new invite.')->send();

            return redirect($panel->getLoginUrl());
        }

        // Someone else may be signed in on this computer.
        Auth::logout();
        $request->session()->invalidate();

        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        Auth::login($user);

        return redirect("/{$panel->getPath()}");
    }
}
