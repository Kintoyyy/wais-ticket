<?php

namespace App\Services\Tickets;

use App\Enums\CloseReason;
use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Jobs\CheckPager;
use App\Models\AiNote;
use App\Models\Asset;
use App\Models\Attachment;
use App\Models\Escalation;
use App\Models\IssueType;
use App\Models\Site;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Notifications\CompanyTicketUpdate;
use App\Notifications\StaffAlert;
use App\Notifications\TicketAlert;
use App\Services\Mail\TicketEmail;
use App\Services\Pager\Pager;
use App\Services\Support\OnCall;
use App\Services\Support\SlaClock;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The only code that changes tickets, so every panel and channel follows the same rules.
 * A null actor means the system did it (LibreNMS, scheduled jobs).
 */
class TicketService
{
    public const ATTACHMENT_DISK = 'local';

    public const ATTACHMENT_DIR = 'ticket-attachments';

    /** Suppresses back-to-back LibreNMS ticket alerts and parallel paging for the same company. */
    private const LIBRENMS_ALERT_COOLDOWN_MINUTES = 15;

    /** Keeps a flapping LibreNMS ticket from ringing phones again straight away. */
    private const LIBRENMS_FLAP_COOLDOWN_MINUTES = 30;

    public const ATTACHMENT_TYPES = [
        'image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/heic', 'image/heif',
        'application/pdf', 'text/plain', 'text/csv', 'application/zip', 'video/mp4',
    ];

    private const FIELDS = [
        'telco_id', 'issue_type_id', 'contact_name', 'site_id', 'asset_id', 'type', 'severity', 'subject',
        'description', 'answers', 'subscribers_affected', 'telco_reference', 'vendor_reference', 'follow_up_to_id',
    ];

    public function __construct(private AutoAssigner $assigner, private SlaClock $clock, private OnCall $onCall) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $files  stored path => original name
     */
    public function create(array $data, TicketSource $source, ?User $actor, array $files = []): Ticket
    {
        $data = Arr::only($data, self::FIELDS);

        if ($actor?->isTelcoUser()) {
            $data['telco_id'] = $actor->telco_id;
        }

        $issueType = isset($data['issue_type_id']) ? IssueType::find($data['issue_type_id']) : null;

        if ($issueType && ! $issueType->in_scope) {
            throw ValidationException::withMessages([
                'issue_type_id' => $issueType->out_of_scope_message ?: 'This kind of issue is outside our support scope.',
            ]);
        }

        $this->checkBelongsToTelco(Asset::class, 'asset_id', $data);
        $this->checkBelongsToTelco(Site::class, 'site_id', $data);

        return DB::transaction(function () use ($data, $source, $actor, $files, $issueType): Ticket {
            $assignee = $this->assigner->pick($issueType, Telco::find($data['telco_id'] ?? null));

            $ticket = Ticket::create([
                ...$data,
                'severity' => $data['severity'] ?? $issueType?->default_severity ?? Severity::S3,
                'source' => $source,
                'status' => TicketStatus::New,
                'team_id' => $issueType?->team_id,
                'assignee_id' => $assignee?->id,
                'requester_id' => $actor?->isTelcoUser() ? $actor->id : null,
                'created_by_id' => $actor?->id,
                'last_activity_at' => now(),
            ]);

            $this->clock->refresh($ticket);
            $this->attach($ticket, null, $files, $actor);
            $this->record($ticket, 'created', $actor, ['source' => $source->value]);

            if ($assignee) {
                $this->record($ticket, 'assigned', null, ['to' => $assignee->name, 'auto' => true]);
            }

            if ($ticket->severity->isUrgent() && ! $this->alreadyPagingCompany($ticket)) {
                $this->markUrgent($ticket, $actor);
            }

            $this->notify($this->newTicketRecipients($ticket, $assignee), $ticket, 'new', $actor);

            if ($actor?->isTelcoUser()) {
                $actor->notify(new CompanyTicketUpdate($ticket, 'received'));
            } elseif ($actor) {
                $this->emailCompany($ticket, 'opened', $actor);
            }

            return $ticket;
        });
    }

    /**
     * Returns the saved message. Replying to a long-closed ticket starts a follow-up, so check its ticket.
     *
     * @param  array<string, string>  $files  stored path => original name
     * @param  list<string>  $alreadyEmailed  addresses that have it already
     */
    public function reply(Ticket $ticket, ?User $actor, string $body, bool $internal, TicketSource $channel, array $files = [], array $alreadyEmailed = [], ?int $replyToId = null): TicketMessage
    {
        $this->authorizeView($ticket, $actor);

        if ($ticket->merged_into_id) {
            throw ValidationException::withMessages(['body' => 'This ticket was merged into another one. Please reply there.']);
        }

        $fromTelco = $actor?->isTelcoUser() ?? false;
        $internal = $internal && ! $fromTelco;
        $replyTo = $this->resolveReplyTarget($ticket, $replyToId, $fromTelco, $internal);
        $mentioned = $this->resolveMentions($ticket, $actor, $body, $internal);

        return DB::transaction(function () use ($ticket, $actor, $body, $internal, $channel, $files, $fromTelco, $alreadyEmailed, $replyTo, $mentioned): TicketMessage {
            if ($fromTelco && $ticket->status === TicketStatus::Closed && $ticket->closed_at?->lt(now()->subDays(config('support.tickets.reopen_days')))) {
                return $this->followUp($ticket, $actor, $body, $channel, $files);
            }

            $message = $ticket->messages()->create([
                'user_id' => $actor?->id,
                'reply_to_id' => $replyTo?->id,
                'body' => $body,
                'mentions' => $mentioned->isNotEmpty() ? $mentioned->pluck('id')->values()->all() : null,
                'is_internal' => $internal,
                'channel' => $channel->value,
            ]);
            $this->attach($ticket, $message, $files, $actor);
            $ticket->update(['last_activity_at' => now()]);
            $this->markSeen($ticket, $actor);

            $mentionedStaff = $mentioned->filter(fn (User $u) => $u->isStaff() && $u->id !== $actor?->id);
            $mentionedTelco = $internal
                ? collect()
                : $mentioned->filter(fn (User $u) => $u->isTelcoUser() && $u->telco_id === $ticket->telco_id && $u->id !== $actor?->id);

            if ($fromTelco) {
                TicketEmail::resetCompanyReplyCooldown($ticket->id);

                if (! $ticket->status->isActive() || $ticket->status === TicketStatus::WaitingTelco) {
                    $this->changeStatus($ticket, TicketStatus::Open, $actor);
                }

                $this->notify($mentionedStaff, $ticket, 'mentioned', $actor);
                $this->notify($this->followers($ticket)->reject(fn (User $u) => $mentionedStaff->contains('id', $u->id)), $ticket, 'replied', $actor);

                if ($mentionedTelco->isNotEmpty()) {
                    Notification::send($mentionedTelco, new CompanyTicketUpdate($ticket, 'mentioned', $message));
                }
            } elseif ($actor && ! $internal) {
                if (! $ticket->first_responded_at) {
                    $ticket->update(['first_responded_at' => now()]);
                }

                if ($ticket->status === TicketStatus::New) {
                    $this->changeStatus($ticket, TicketStatus::Open, $actor);
                }

                $this->notify($mentionedStaff, $ticket, 'mentioned', $actor);
                $this->emailCompany($ticket, 'replied', $actor, $message, $alreadyEmailed, $mentionedTelco);
            } elseif ($actor && $internal) {
                $this->notify($mentionedStaff, $ticket, 'mentioned', $actor);
            }

            return $message;
        });
    }

    /** Removes the body and files of a message for everyone in the conversation. */
    public function unsend(TicketMessage $message, User $actor): void
    {
        $ticket = $message->ticket;

        if (! $ticket) {
            throw new AuthorizationException;
        }

        $this->authorizeView($ticket, $actor);

        if ($ticket->merged_into_id) {
            throw ValidationException::withMessages(['message' => 'This ticket was merged into another one.']);
        }

        if ($message->user_id === null || $message->user_id !== $actor->id) {
            throw new AuthorizationException('You can only unsend your own messages.');
        }

        if ($message->isUnsent()) {
            return;
        }

        DB::transaction(function () use ($message): void {
            $message->attachments()->get()->each->delete();
            $message->update([
                'body' => '',
                'mentions' => null,
                'unsent_at' => now(),
            ]);
        });
    }

    /**
     * Active people the actor may @mention on this ticket.
     *
     * @return Collection<int, User>
     */
    public function mentionableUsers(Ticket $ticket, ?User $actor, bool $includeTelco = true): Collection
    {
        if ($actor === null || $actor->isStaff()) {
            $staff = User::query()
                ->whereNull('telco_id')
                ->where('is_active', true)
                ->orderBy('name')
                ->get();

            $telco = $includeTelco
                ? User::query()
                    ->where('telco_id', $ticket->telco_id)
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->get()
                : collect();

            return $staff->concat($telco)->unique('id')->values();
        }

        $colleagues = User::query()
            ->where('telco_id', $ticket->telco_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $staffIds = TicketMessage::withoutGlobalScopes()
            ->where('ticket_id', $ticket->id)
            ->where('is_internal', false)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->push($ticket->assignee_id)
            ->filter()
            ->unique();

        $staff = $staffIds->isNotEmpty()
            ? User::query()
                ->whereIn('id', $staffIds)
                ->whereNull('telco_id')
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
            : collect();

        return $colleagues->concat($staff)->unique('id')->values();
    }

    public function changeStatus(Ticket $ticket, TicketStatus $status, ?User $actor, ?CloseReason $reason = null, ?string $resolution = null): void
    {
        $this->authorizeView($ticket, $actor);
        $from = $ticket->status;

        if ($from === $status) {
            return;
        }

        $done = ! $status->isActive();

        DB::transaction(function () use ($ticket, $status, $actor, $reason, $resolution, $from, $done): void {
            $ticket->update([
                'status' => $status,
                'close_reason' => $done ? ($reason ?? $ticket->close_reason ?? CloseReason::Fixed) : null,
                'resolved_at' => $done ? ($ticket->resolved_at ?? now()) : null,
                'resolution' => $done && $actor?->isStaff() && filled($resolution) ? $resolution : $ticket->resolution,
                'closed_at' => $status === TicketStatus::Closed ? now() : null,
                'last_activity_at' => now(),
            ]);

            $this->record($ticket, 'status_changed', $actor, ['from' => $from->value, 'to' => $status->value]);
            $this->clock->refresh($ticket);

            if (! $done && ! $from->isActive()) {
                if ($ticket->assignee && ! $ticket->assignee->is_active) {
                    // Whoever handled it has since left.
                    $ticket->update(['assignee_id' => null]);
                    $this->record($ticket, 'assigned', null, ['to' => null]);
                }

                // Reopened, so it can be late all over again.
                Escalation::where('ticket_id', $ticket->id)->where('kind', 'like', 'resolve%')->delete();

                if ($ticket->severity->isUrgent() && ! ($ticket->source === TicketSource::LibreNms && $actor === null && $ticket->urgent_since?->gte(now()->subMinutes(self::LIBRENMS_FLAP_COOLDOWN_MINUTES)))) {
                    $this->markUrgent($ticket, $actor);
                }
            }

            $this->markSeen($ticket, $actor);
            $this->checkPager($ticket);

            // Merged tickets carry on as another one, so nothing has ended.
            if ($done && $from->isActive() && $actor?->isStaff() && ! $ticket->merged_into_id) {
                $this->emailCompany($ticket, $status === TicketStatus::Resolved ? 'resolved' : 'closed', $actor);
            }
        });
    }

    public function assign(Ticket $ticket, ?User $assignee, User $actor): void
    {
        $this->authorizeStaff($actor);

        if ($assignee && ! $assignee->isStaff()) {
            throw ValidationException::withMessages(['assignee_id' => 'Tickets can only be assigned to our own staff.']);
        }

        if ($ticket->assignee_id === $assignee?->id) {
            return;
        }

        DB::transaction(function () use ($ticket, $assignee, $actor): void {
            $ticket->update(['assignee_id' => $assignee?->id]);
            $this->record($ticket, 'assigned', $actor, ['to' => $assignee?->name]);

            if ($assignee) {
                $this->notify(collect([$assignee]), $ticket, 'assigned', $actor);
            }

            if ($assignee?->is($actor)) {
                $this->markSeen($ticket, $actor);
            }
        });
    }

    /** Someone is on it, so our phones stop ringing. */
    public function acknowledge(Ticket $ticket, User $actor, ?CarbonInterface $at = null): void
    {
        $this->authorizeStaff($actor);

        DB::transaction(function () use ($ticket, $actor, $at): void {
            if ($this->markSeen($ticket, $actor, $at)) {
                $this->record($ticket, 'acknowledged', $actor);
            }
        });
    }

    /** @param  array<string, mixed>  $data */
    public function updateDetails(Ticket $ticket, array $data, User $actor): void
    {
        $this->authorizeStaff($actor);

        $data = Arr::only($data, ['issue_type_id', 'type', 'severity', 'asset_id', 'site_id', 'subscribers_affected', 'telco_reference', 'vendor_reference', 'resolution']);
        $this->checkBelongsToTelco(Asset::class, 'asset_id', [...$data, 'telco_id' => $ticket->telco_id]);
        $this->checkBelongsToTelco(Site::class, 'site_id', [...$data, 'telco_id' => $ticket->telco_id]);

        DB::transaction(function () use ($ticket, $data, $actor): void {
            $before = $ticket->severity;
            $ticket->fill($data);

            if ($changed = array_keys($ticket->getDirty())) {
                $ticket->last_activity_at = now();
                $ticket->save();
                $this->record($ticket, 'details_changed', $actor, ['fields' => $changed]);

                if (in_array('severity', $changed, true)) {
                    $this->clock->refresh($ticket);
                    Escalation::where('ticket_id', $ticket->id)->delete();

                    // S1 is worse than S2.
                    if ($ticket->severity->isUrgent() && $ticket->severity->value < $before->value) {
                        $this->markUrgent($ticket, $actor);
                    }

                    $this->checkPager($ticket);
                }
            }
        });
    }

    /**
     * Removes a ticket for good, with its messages, files and history. Meant for clearing out tests:
     * real tickets are closed or merged instead, so only admins may do this.
     */
    public function delete(Ticket $ticket, User $actor): void
    {
        if (! $actor->can('delete', $ticket)) {
            throw new AuthorizationException('Only admins can delete tickets.');
        }

        DB::transaction(function () use ($ticket): void {
            // One by one, so each file leaves the disk too.
            Attachment::withoutGlobalScopes()->where('ticket_id', $ticket->id)->get()->each->delete();
            AiNote::whereMorphedTo('subject', $ticket)->delete();
            // Bell notifications that would now open a missing page.
            DatabaseNotification::query()->where(fn (Builder $query) => collect(['"', '/', '?', '#'])
                ->each(fn (string $end) => $query->orWhere('data', 'like', "%tickets_/{$ticket->id}{$end}%")
                    ->orWhere('data', 'like', "%tickets/{$ticket->id}{$end}%")))->delete();
            $ticket->delete();
        });

        Log::notice("Ticket {$ticket->number} deleted", ['by' => $actor->email, 'telco_id' => $ticket->telco_id, 'subject' => $ticket->subject]);
    }

    public function merge(Ticket $source, Ticket $target, User $actor): void
    {
        $this->authorizeStaff($actor);

        $problem = match (true) {
            $source->is($target) => 'A ticket cannot be merged into itself.',
            $source->telco_id !== $target->telco_id => 'Only tickets from the same company can be merged.',
            $source->merged_into_id !== null => 'This ticket has already been merged.',
            $target->merged_into_id !== null => 'That ticket was itself merged into another one.',
            default => null,
        };

        if ($problem) {
            throw ValidationException::withMessages(['target_id' => $problem]);
        }

        DB::transaction(function () use ($source, $target, $actor): void {
            $opening = $target->messages()->create([
                'user_id' => $source->requester_id,
                'body' => "Merged from {$source->number}: {$source->subject}\n\n{$source->description}",
                'is_internal' => false,
                'channel' => $source->source->value,
            ]);

            // Files on the ticket itself follow its opening text; the rest follow their own message.
            $source->attachments()->whereNull('ticket_message_id')->update(['ticket_message_id' => $opening->id]);
            $source->attachments()->update(['ticket_id' => $target->id]);
            $source->messages()->update(['ticket_id' => $target->id]);
            $source->alerts()->update(['ticket_id' => $target->id]);
            $target->watchers()->syncWithoutDetaching($source->watchers()->pluck('users.id'));

            $source->update(['merged_into_id' => $target->id]);
            // Anything merged into this one earlier should point at where it ended up.
            Ticket::where('merged_into_id', $source->id)->update(['merged_into_id' => $target->id]);
            $this->changeStatus($source, TicketStatus::Closed, $actor, CloseReason::Duplicate);
            $this->record($target, 'merged', $actor, ['from' => $source->number]);
            $target->update(['last_activity_at' => now()]);
        });
    }

    public function logTime(Ticket $ticket, int $minutes, ?string $note, User $actor): void
    {
        $this->authorizeStaff($actor);
        $ticket->timeEntries()->create(['user_id' => $actor->id, 'minutes' => $minutes, 'note' => $note]);
    }

    /** One to five stars, from the company, once the work is done. */
    public function rate(Ticket $ticket, int $stars, ?string $comment, User $actor): void
    {
        if (! $actor->isTelcoUser() || $actor->cannot('view', $ticket) || $ticket->status->isActive()) {
            throw new AuthorizationException;
        }

        DB::transaction(function () use ($ticket, $stars, $comment, $actor): void {
            $ticket->update(['rating' => max(1, min(5, $stars)), 'rating_comment' => $comment]);
            $this->record($ticket, 'rated', $actor, ['stars' => $ticket->rating]);

            if ($ticket->rating <= 2) {
                Notification::send($this->onCall->supervisors(), new StaffAlert(
                    "Low rating: {$ticket->number}",
                    "{$ticket->telco->name} gave {$ticket->rating} of 5. {$comment}",
                    url("/admin/tickets/{$ticket->id}"),
                ));
            }
        });
    }

    /** Open tickets from the same company that may be the same problem. */
    public function similar(int $telcoId, ?int $issueTypeId, ?int $assetId, ?string $subject): Collection
    {
        $words = collect(preg_split('/\W+/u', mb_strtolower((string) $subject)))
            ->filter(fn (string $w) => mb_strlen($w) >= 4)->unique()->take(6);

        if (! $issueTypeId && ! $assetId && $words->isEmpty()) {
            return collect();
        }

        return Ticket::query()
            ->active()
            ->where('telco_id', $telcoId)
            ->where(function (Builder $q) use ($issueTypeId, $assetId, $words): void {
                $q->when($issueTypeId, fn (Builder $q) => $q->orWhere('issue_type_id', $issueTypeId))
                    ->when($assetId, fn (Builder $q) => $q->orWhere('asset_id', $assetId));
                $words->each(fn (string $w) => $q->orWhere('subject', 'like', "%{$w}%"));
            })
            ->latest('last_activity_at')
            ->limit(5)
            ->get();
    }

    private function followUp(Ticket $old, User $actor, string $body, TicketSource $channel, array $files): TicketMessage
    {
        $ticket = $this->create([
            ...$old->only(['telco_id', 'issue_type_id', 'asset_id', 'site_id', 'type']),
            // A type that has since gone out of scope must not block the reply.
            'issue_type_id' => $old->issueType?->in_scope ? $old->issue_type_id : null,
            'severity' => $old->severity,
            'subject' => str($old->subject)->limit(200)->prepend('Follow-up: ')->value(),
            'description' => $body,
            'follow_up_to_id' => $old->id,
        ], $channel, $actor);

        $message = $ticket->messages()->create([
            'user_id' => $actor->id, 'body' => $body, 'is_internal' => false, 'channel' => $channel->value,
        ]);
        $this->attach($ticket, $message, $files, $actor);

        return $message;
    }

    /** @param  array<string, string>  $files */
    private function attach(Ticket $ticket, ?TicketMessage $message, array $files, ?User $actor): void
    {
        foreach ($files as $path => $name) {
            $ticket->attachments()->create(['ticket_message_id' => $message?->id, 'user_id' => $actor?->id, ...self::fileDetails($path, $name)]);
        }
    }

    /**
     * Checks an uploaded file, and gives what is recorded about it.
     *
     * @return array{path: string, name: string, mime_type: string, size: int}
     *
     * @throws ValidationException
     */
    public static function fileDetails(string $path, string $name): array
    {
        $disk = Storage::disk(self::ATTACHMENT_DISK);
        $valid = str_starts_with($path, self::ATTACHMENT_DIR.'/') && ! str_contains($path, '..') && $disk->exists($path);
        $mime = $valid ? $disk->mimeType($path) : null;

        if (! in_array($mime, self::ATTACHMENT_TYPES, true)) {
            throw ValidationException::withMessages(['attachments' => "{$name} isn't a file type we accept."]);
        }

        return ['path' => $path, 'name' => $name, 'mime_type' => $mime, 'size' => $disk->size($path)];
    }

    /** @param  array<string, mixed>  $data */
    private function checkBelongsToTelco(string $model, string $key, array $data): void
    {
        if (filled($data[$key] ?? null) && ! $model::whereKey($data[$key])->where('telco_id', $data['telco_id'])->exists()) {
            throw ValidationException::withMessages([$key => 'That does not belong to this company.']);
        }
    }

    private function authorizeView(Ticket $ticket, ?User $actor): void
    {
        if ($actor && ! $actor->can('view', $ticket)) {
            throw new AuthorizationException;
        }
    }

    private function authorizeStaff(User $actor): void
    {
        if (! $actor->isStaff()) {
            throw new AuthorizationException;
        }
    }

    /** @param  array<string, mixed>  $data */
    private function record(Ticket $ticket, string $type, ?User $actor, array $data = []): void
    {
        $ticket->events()->create(['user_id' => $actor?->id, 'type' => $type, 'data' => $data]);
    }

    /** Starts our phones ringing. */
    private function markUrgent(Ticket $ticket, ?User $actor): void
    {
        $ticket->update(['urgent_since' => now(), 'acknowledged_at' => null, 'acknowledged_by_id' => null]);

        // Whoever would be rung is the one telling us, so they already know.
        if ($actor && $this->onCall->people()->contains('id', $actor->id)) {
            $this->markSeen($ticket, $actor);
        }

        $this->checkPager($ticket);
    }

    /** Any sign that one of us is working on an urgent ticket counts as acknowledging it. */
    private function markSeen(Ticket $ticket, ?User $actor, ?CarbonInterface $at = null): bool
    {
        // Asked of the database, because two people may do this at once.
        if (! $actor?->isStaff() || ! Ticket::whereKey($ticket->id)->whereNotNull('urgent_since')->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => $at ?? now(), 'acknowledged_by_id' => $actor->id])) {
            return false;
        }

        $ticket->forceFill(['acknowledged_at' => $at ?? now(), 'acknowledged_by_id' => $actor->id])->syncOriginalAttributes(['acknowledged_at', 'acknowledged_by_id']);
        $this->checkPager($ticket);

        return true;
    }

    private function checkPager(Ticket $ticket): void
    {
        if (Pager::enabled() && $ticket->urgent_since) {
            CheckPager::dispatch($ticket->id);
        }
    }

    /** The assignee; supervisors too when nobody could be assigned; supervisors and the team for a total outage. */
    private function newTicketRecipients(Ticket $ticket, ?User $assignee): Collection
    {
        $people = collect([$assignee])->filter();

        if (! $assignee || $ticket->severity === Severity::S1) {
            $people = $people->merge($this->onCall->supervisors());
        }

        if ($ticket->severity === Severity::S1) {
            $people = $people->merge($this->onCall->people());
        }

        if ($ticket->severity === Severity::S1 && $ticket->team) {
            $people = $people->merge($ticket->team->users);
        }

        return $people;
    }

    private function followers(Ticket $ticket): Collection
    {
        $people = collect([$ticket->assignee])->merge($ticket->watchers)->filter(fn (?User $user) => $user?->is_active);

        return $people->isEmpty() ? $this->onCall->supervisors() : $people;
    }

    private function resolveReplyTarget(Ticket $ticket, ?int $replyToId, bool $fromTelco, bool $internal): ?TicketMessage
    {
        if ($replyToId === null) {
            return null;
        }

        $target = TicketMessage::withoutGlobalScopes()
            ->where('ticket_id', $ticket->id)
            ->find($replyToId);

        if (! $target || $target->isUnsent()) {
            throw ValidationException::withMessages(['reply_to_id' => 'That message is no longer available to reply to.']);
        }

        if ($target->is_internal && ($fromTelco || ! $internal)) {
            throw ValidationException::withMessages(['reply_to_id' => 'Internal notes can only be replied to with another internal note.']);
        }

        return $target;
    }

    /** @return Collection<int, User> */
    private function resolveMentions(Ticket $ticket, ?User $actor, string $body, bool $internal): Collection
    {
        if (! str_contains($body, '@')) {
            return collect();
        }

        return $this->mentionableUsers($ticket, $actor, ! $internal)
            ->sortByDesc(fn (User $u) => mb_strlen($u->name))
            ->filter(fn (User $u) => preg_match('/(?:^|[\s(\[{\'".,;!?])@'.preg_quote($u->name, '/').'(?=$|[\s)\]}\'".,;:!?])/iu', $body) === 1)
            ->unique('id')
            ->values();
    }

    /** Whoever reported it and anyone from the company who joined in, or its managers when nobody did. */
    private function emailCompany(Ticket $ticket, string $what, User $actor, ?TicketMessage $message = null, array $except = [], ?Collection $mentioned = null): void
    {
        $company = fn () => User::where('telco_id', $ticket->telco_id)->where('is_active', true);
        $people = $company()->where(fn (Builder $q) => $q
            ->whereKey($ticket->requester_id)
            ->orWhereIn('id', $ticket->messages()->whereNotNull('user_id')->select('user_id'))
            ->orWhereHas('watchedTickets', fn (Builder $q) => $q->withoutGlobalScope('telco')->whereKey($ticket->id)))->get();

        if ($people->isEmpty()) {
            $people = $company()->where('role', Role::TelcoManager)->get();
        }

        $filter = fn (User $user): bool => $user->is($actor) || in_array(strtolower($user->email), $except, true);
        $mentionedUsers = ($mentioned ?? collect())->reject($filter)->unique('id');

        if ($mentionedUsers->isNotEmpty()) {
            Notification::send($mentionedUsers, new CompanyTicketUpdate($ticket, 'mentioned', $message));
        }

        $others = $people->reject(fn (User $user) => $filter($user) || $mentionedUsers->contains('id', $user->id));

        if ($others->isNotEmpty()) {
            Notification::send($others, new CompanyTicketUpdate($ticket, $what, $message));
        }
    }

    /** Avoids starting a second parallel pager loop when this company's LibreNMS incident is already being paged. */
    private function alreadyPagingCompany(Ticket $ticket): bool
    {
        if ($ticket->source !== TicketSource::LibreNms) {
            return false;
        }

        return Ticket::active()
            ->where('telco_id', $ticket->telco_id)
            ->where('source', TicketSource::LibreNms)
            ->whereKeyNot($ticket->id)
            ->when($ticket->severity === Severity::S1, fn (Builder $q) => $q->where('severity', Severity::S1))
            ->where('urgent_since', '>=', now()->subMinutes(self::LIBRENMS_ALERT_COOLDOWN_MINUTES))
            ->exists();
    }

    private function notify(Collection $people, Ticket $ticket, string $what, ?User $actor): void
    {
        $people = $people->unique('id')->filter(fn (User $u) => $u->isStaff() && $u->is_active && $u->id !== $actor?->id);

        if ($ticket->source === TicketSource::LibreNms && $what === 'new') {
            $people = $people->filter(fn (User $u) => Cache::add(
                "librenms:alert:{$ticket->telco_id}:{$u->id}",
                true,
                now()->addMinutes(self::LIBRENMS_ALERT_COOLDOWN_MINUTES),
            ));
        }

        if ($people->isNotEmpty()) {
            Notification::send($people, new TicketAlert($ticket, $what));
        }
    }
}
