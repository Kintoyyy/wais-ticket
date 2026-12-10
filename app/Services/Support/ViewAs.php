<?php

namespace App\Services\Support;

use App\Models\User;
use App\Services\Audit\Audit;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Lets an admin see the app as someone else does, a company's manager or one of our team, then come back.
 * Everything done meanwhile is in the audit log under both names.
 */
class ViewAs
{
    private const KEY = 'viewing_as.admin_id';

    public function __construct(private Audit $audit) {}

    public function canView(User $admin, User $person): bool
    {
        return $admin->isAdmin() && ! $person->isAdmin() && ! $person->is($admin) && $person->is_active && ! $this->isActive()
            && $person->canAccessPanel(Filament::getPanel($person->isStaff() ? 'admin' : 'portal'));
    }

    /** Switches to the person. Says where to go next. */
    public function start(User $admin, User $person): string
    {
        if (! $this->canView($admin, $person)) {
            throw new AuthorizationException('You can\'t view the app as this person.');
        }

        $this->audit->record('viewed as', $person, user: $admin);
        session()->put(self::KEY, $admin->id);
        $this->switchTo($person);

        return Filament::getPanel($person->isStaff() ? 'admin' : 'portal')->getUrl();
    }

    /** Back to the admin's own account. Says where to go next. */
    public function stop(): string
    {
        $admin = User::find(session()->pull(self::KEY));
        $person = Auth::user();

        if (! $admin?->isAdmin() || ! $admin->is_active) {
            Auth::logout();
            session()->invalidate();

            return Filament::getPanel('admin')->getLoginUrl();
        }

        $this->switchTo($admin);
        $this->audit->record('stopped viewing as', $person, user: $admin);

        return $person ? route('filament.admin.resources.people.index') : Filament::getPanel('admin')->getUrl();
    }

    public function isActive(): bool
    {
        return session()->has(self::KEY);
    }

    /** The admin behind the current session, while they view as someone else. */
    public function admin(): ?User
    {
        return $this->isActive() ? User::find(session(self::KEY)) : null;
    }

    private function switchTo(User $user): void
    {
        $guard = Auth::getDefaultDriver();
        // Quietly, so it doesn't read as the person signing in themselves.
        Auth::guard($guard)->setUser($user);
        session()->put(Auth::guard($guard)->getName(), $user->getAuthIdentifier());
        // The session checks the password it started with; it starts again with this person's.
        session()->forget("password_hash_{$guard}");
        session()->migrate(true);
    }
}
