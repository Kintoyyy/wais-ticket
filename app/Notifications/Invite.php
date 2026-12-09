<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** Lets someone we just added choose a password and sign in. */
class Invite extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 60;

    public function __construct(public ?string $invitedBy = null)
    {
        $this->afterCommit();
    }

    /** Emails have their own worker, so slow background work never holds them up. @return array<string, string> */
    public function viaQueues(): array
    {
        return ['mail' => 'mail'];
    }

    public function via(object $notifiable): array
    {
        return $notifiable->canBeInvited() ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $app = config('app.name');
        $company = $notifiable->telco;
        $place = $company?->name ?? "the {$app} support team";
        $until = $notifiable->temporary_password_until;

        return (new MailMessage)->subject($company ? "{$company->name} invited you to {$app}" : "You're invited to {$app}")->view(['mail.invite', 'mail.invite-text'], [
            'heading' => "You're invited to {$app}",
            'intro' => $this->invitedBy ? "{$this->invitedBy} added you to {$place}." : "You've been added to {$place}.",
            'name' => $notifiable->name,
            'why' => $company
                ? "{$app} is where {$company->name} reports IT problems to us and follows them until they're fixed. Choose a password to get started."
                : "{$app} is where we handle every company's IT problems. Choose a password to get started.",
            'url' => url(URL::temporarySignedRoute('invite', $until, ['user' => $notifiable, 'code' => $notifiable->inviteCode()], absolute: false)),
            'button' => 'Accept invite',
            'until' => $until->timezone(config('app.display_timezone'))->format('F j, Y'),
            'place' => $place,
            'logo' => $this->logo($notifiable),
            'initials' => str($company?->name ?? $app)->explode(' ')->take(2)->map(fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
            'detailsTitle' => $company ? 'Your company' : 'Your account',
            'details' => $this->details($notifiable),
            'steps' => $this->steps($notifiable),
        ]);
    }

    /** @return array<string, string> */
    private function details(User $user): array
    {
        return array_filter([
            'Company' => $user->telco?->name,
            'Your role' => $user->role->getLabel(),
            'You sign in with' => $user->email,
            'Added by' => $this->invitedBy,
            'Your contact at '.config('app.name') => $user->telco?->accountManager?->name,
            'Need help? Write to' => $user->telco ? config('support.email') : null,
        ]);
    }

    /** @return list<string> */
    private function steps(User $user): array
    {
        return array_values(array_filter($user->isTelcoUser() ? [
            'Report a problem in a minute, with photos or files',
            'Chat with the person fixing it, and see when it\'s done',
            'See every problem your company has reported',
            $user->isTelcoManager() ? 'Add your own staff, so they can report problems too' : null,
        ] : [
            'See and answer tickets from every company',
            'Find each company\'s devices, contacts and notes beside its tickets',
            config('app.require_staff_mfa') ? 'Keep it safe: you\'ll set up two-step sign-in with an app on your phone' : null,
        ]));
    }

    /** Only kinds that every email app can show. */
    private function logo(User $user): ?string
    {
        $path = $user->telco?->logo_path;
        $disk = Storage::disk('public');

        return $path && $disk->exists($path) && in_array($disk->mimeType($path), ['image/png', 'image/jpeg', 'image/gif'], true) ? $disk->path($path) : null;
    }
}
