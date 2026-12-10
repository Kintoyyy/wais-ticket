<?php

namespace App\Services\People;

use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Models\IssueType;
use App\Models\OnCallShift;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\Invite;
use App\Services\Tickets\TicketService;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The only code that sets someone's role, company, access or temporary password. */
class UserAccounts
{
    /** No 0/O or 1/I/L, so it survives being read out over the phone. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private TicketService $tickets) {}

    /** @return array{User, string} the new person and their temporary password */
    public function create(array $data, User $actor): array
    {
        if ($actor->cannot('create', User::class)) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($data, $actor): array {
            $user = new User;
            $password = $this->setTemporaryPassword($user);
            $this->fillAndSave($user, $data, $actor);
            $this->sendVerification($user, $actor);

            return [$user, $password];
        });
    }

    public function update(User $user, array $data, User $actor): User
    {
        if ($actor->cannot('update', $user)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($user, $data, $actor): void {
            $this->fillAndSave($user, $data, $actor);

            // A new address, or a promotion to a role that needs a verified one.
            if ($user->wasChanged(['email', 'role']) && $user->isWaitingForVerification()) {
                $this->sendVerification($user, $actor);
            }
        });

        return $user;
    }

    /** For someone who forgot theirs. Signs them out everywhere. */
    public function resetPassword(User $user, User $actor): string
    {
        if ($actor->cannot('resetPassword', $user)) {
            throw new AuthorizationException;
        }

        $password = $this->setTemporaryPassword($user);
        $user->forceFill(['remember_token' => Str::random(60)])->save();

        return $password;
    }

    /** Their name stays on past tickets; everything else that identifies them or lets them in goes. */
    public function delete(User $user, User $actor): void
    {
        if ($actor->cannot('delete', $user)) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($user, $actor): void {
            if ($user->isStaff()) {
                $user->assignedTickets()->whereIn('status', TicketStatus::active())->get()->each(fn (Ticket $ticket) => $this->tickets->assign($ticket, null, $actor));
            }

            IssueType::where('default_assignee_id', $user->id)->update(['default_assignee_id' => null]);
            Telco::where('account_manager_id', $user->id)->update(['account_manager_id' => null]);
            OnCallShift::where('user_id', $user->id)->where('ends_at', '>', now())->delete();
            $user->teams()->detach();
            $user->watchedTickets()->detach();
            $user->pushSubscriptions()->delete();
            $user->notifications()->delete();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();

            $user->forceFill([
                // Frees the address, in case they are added again.
                'email' => "deleted-{$user->id}@deleted.invalid", 'password' => Str::random(60), 'remember_token' => null, 'is_active' => false,
                'phone' => null, 'telegram_chat_id' => null, 'ntfy_topic' => null, 'app_authentication_secret' => null, 'app_authentication_recovery_codes' => null,
            ])->save();
            $user->delete();
        });
    }

    /** New people get an invite instead, which verifies their address too. Required for admins and managers. For others it is optional, and lets ticket emails include the reply itself. */
    public function sendVerification(User $user, ?User $actor = null): void
    {
        if ($user->email_verified_at) {
            return;
        }

        if ($user->canBeInvited()) {
            $user->notify(new Invite($actor?->name));

            return;
        }

        $notification = new VerifyEmail;
        $notification->url = Filament::getPanel($user->isStaff() ? 'admin' : 'portal')->getVerifyEmailUrl($user);
        $notification->afterCommit();
        $user->notify($notification);
    }

    private function fillAndSave(User $user, array $data, User $actor): void
    {
        $role = $data['role'] instanceof Role ? $data['role'] : Role::from($data['role']);

        // A company manager can only ever add people to their own company.
        if (! $actor->isAdmin() && $role->isStaff()) {
            throw new AuthorizationException;
        }

        $telcoId = match (true) {
            $role->isStaff() => null,
            $actor->isAdmin() => $data['telco_id'] ?? null,
            default => $actor->telco_id,
        };

        if (! $role->isStaff() && ! $telcoId) {
            throw ValidationException::withMessages(['data.telco_id' => 'Choose which company this person works for.']);
        }

        $user->fill(Arr::only($data, ['name', 'job_title', 'email', 'phone', 'telegram_chat_id', 'is_available']));

        // Nobody can lock themselves out or promote themselves.
        if (! $user->is($actor)) {
            $user->forceFill(['role' => $role, 'telco_id' => $telcoId, 'is_active' => $data['is_active'] ?? true]);
        }

        $user->save();
    }

    private function setTemporaryPassword(User $user): string
    {
        $last = strlen(self::ALPHABET) - 1;
        $password = collect(range(1, 3))
            ->map(fn () => implode('', array_map(fn () => self::ALPHABET[random_int(0, $last)], range(1, 4))))
            ->implode('-');

        $user->forceFill(['password' => $password, 'temporary_password_until' => now()->addDays(config('support.passwords.temporary_days'))]);

        return $password;
    }
}
