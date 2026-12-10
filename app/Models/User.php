<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;

// role, telco_id and is_active decide what a person can reach, so they are never mass assignable.
#[Fillable(['name', 'email', 'password', 'phone', 'telegram_chat_id', 'is_available', 'avatar_path', 'muted_emails', 'payment_details', 'job_title', 'ways_to_pay', 'morning_briefing'])]
#[Hidden(['password', 'remember_token', 'ntfy_topic', 'app_authentication_secret', 'app_authentication_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasAvatar, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    /** Pages report in every 15 seconds, so this allows for a weak signal. */
    public const ONLINE_MINUTES = 2;

    protected $attributes = ['is_active' => true, 'is_available' => true];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'temporary_password_until' => 'datetime',
            'last_seen_at' => 'datetime',
            'guide_seen_at' => 'datetime',
            'role' => Role::class,
            'is_active' => 'boolean',
            'is_available' => 'boolean',
            'muted_emails' => 'array',
            'morning_briefing' => 'boolean',
            'ways_to_pay' => 'array',
            // Anyone who has it can read their alerts.
            'ntfy_topic' => 'encrypted',
            'app_authentication_secret' => 'encrypted',
            'app_authentication_recovery_codes' => 'encrypted:array',
        ];
    }

    protected static function booted(): void
    {
        // The old picture isn't needed once it is replaced or removed.
        static::updated(function (User $user): void {
            if ($user->wasChanged('avatar_path') && filled($old = $user->getOriginal('avatar_path'))) {
                Storage::disk('public')->delete($old);
            }
        });

        static::forceDeleted(fn (User $user) => $user->avatar_path && Storage::disk('public')->delete($user->avatar_path));

        static::updating(function (User $user): void {
            // A new address has to be verified again.
            if ($user->isDirty('email') && ! $user->isDirty('email_verified_at')) {
                $user->email_verified_at = null;
            }

            // Choosing their own password by any route ends the temporary one.
            if ($user->isDirty('password') && ! $user->isDirty('temporary_password_until')) {
                $user->temporary_password_until = null;
            }
        });
    }

    public function avatarUrl(): ?string
    {
        return $this->avatar_path ? Storage::disk('public')->url($this->avatar_path) : null;
    }

    public function getFilamentAvatarUrl(): ?string
    {
        return $this->avatarUrl();
    }

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class);
    }

    public function assignedTickets(): HasMany
    {
        return $this->hasMany(Ticket::class, 'assignee_id');
    }

    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    public function watchedTickets(): BelongsToMany
    {
        return $this->belongsToMany(Ticket::class, 'ticket_watchers');
    }

    public function isStaff(): bool
    {
        return $this->telco_id === null && $this->role?->isStaff() === true;
    }

    public function isSupervisor(): bool
    {
        return $this->isStaff() && $this->role !== Role::Agent;
    }

    /** The emails our staff can turn off for themselves. Invitations and password resets always come. */
    public const EMAIL_KINDS = [
        'new_ticket' => 'New tickets',
        'assigned' => 'Tickets assigned to me',
        'urgent' => 'Urgent problems, like a missed fix time or monitoring that stopped',
    ];

    /** Whether they still want this kind of email. */
    public function wantsEmail(string $kind): bool
    {
        return $this->email_verified_at !== null && ! in_array($kind, $this->muted_emails ?? [], true);
    }

    public function isAdmin(): bool
    {
        return $this->isStaff() && $this->role === Role::Admin;
    }

    public function isTelcoUser(): bool
    {
        return $this->telco_id !== null && in_array($this->role, Role::telco(), true);
    }

    /** How our emails are signed: their job title, or the business when they have none. */
    public function signature(): string
    {
        return "— {$this->name}\n".($this->job_title ?: config('app.name'));
    }

    public function isTelcoManager(): bool
    {
        return $this->isTelcoUser() && $this->role === Role::TelcoManager;
    }

    public function isOnline(): bool
    {
        return $this->is_active && ! $this->trashed() && $this->last_seen_at?->gt(now()->subMinutes(self::ONLINE_MINUTES)) === true;
    }

    /** Called while they have a page open in front of them. */
    public function markSeen(): void
    {
        if (! $this->last_seen_at?->gt(now()->subSeconds(45))) {
            // Not a change to the account, so nothing else needs to hear about it.
            static::withoutTimestamps(fn () => $this->forceFill(['last_seen_at' => now()])->saveQuietly());
        }
    }

    /** Admins and company managers control other people's access, so theirs must be a real address. */
    public function needsVerifiedEmail(): bool
    {
        return in_array($this->role, [Role::Admin, Role::TelcoManager], true);
    }

    public function isWaitingForVerification(): bool
    {
        return $this->needsVerifiedEmail() && $this->email_verified_at === null;
    }

    /** Was given a temporary password and hasn't replaced it yet. */
    public function canBeInvited(): bool
    {
        return $this->is_active && $this->temporary_password_until?->isFuture() === true && ! $this->app_authentication_secret
            && ($this->isStaff() || ($this->isTelcoUser() && $this->telco?->is_active === true));
    }

    /** Stops working as soon as their password or address changes. */
    public function inviteCode(): string
    {
        return hash_hmac('sha256', "{$this->id}|{$this->email}|{$this->password}", config('app.key'));
    }

    /** What Filament asks before letting someone past sign-in. */
    public function hasVerifiedEmail(): bool
    {
        // Anyone may verify, even people who don't have to.
        if (request()->routeIs('filament.*.auth.email-verification.verify')) {
            return $this->email_verified_at !== null;
        }

        return ! $this->isWaitingForVerification();
    }

    /** Signed in and past everything that could still hold them up, for the addresses outside the panels. */
    public function canUseApp(): bool
    {
        return $this->is_active && ! $this->temporary_password_until && $this->hasVerifiedEmail()
            && ($this->isStaff() || ($this->isTelcoUser() && $this->telco?->is_active === true));
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active && ! $this->temporary_password_until?->isPast() && match ($panel->getId()) {
            'admin' => $this->isStaff(),
            'portal' => $this->isTelcoUser() && $this->telco?->is_active === true,
            default => false,
        };
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->app_authentication_secret;
    }

    public function saveAppAuthenticationSecret(?string $secret): void
    {
        $this->forceFill(['app_authentication_secret' => $secret])->save();
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->email;
    }

    public function getAppAuthenticationRecoveryCodes(): ?array
    {
        return $this->app_authentication_recovery_codes;
    }

    public function saveAppAuthenticationRecoveryCodes(?array $codes): void
    {
        $this->forceFill(['app_authentication_recovery_codes' => $codes])->save();
    }
}
