<?php

namespace App\Models;

use App\Enums\CloseReason;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Models\Concerns\BelongsToTelco;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ticket extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    /** Only for our staff, so it never travels with the ticket. */
    protected $hidden = ['resolution'];

    protected $attributes = ['type' => 'incident', 'status' => 'new', 'severity' => 's3'];

    protected function casts(): array
    {
        return [
            'type' => TicketType::class,
            'status' => TicketStatus::class,
            'severity' => Severity::class,
            'source' => TicketSource::class,
            'close_reason' => CloseReason::class,
            'answers' => 'array',
            'urgent_since' => 'datetime',
            'acknowledged_at' => 'datetime',
            'first_responded_at' => 'datetime',
            'resolved_at' => 'datetime',
            'closed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'response_due_at' => 'datetime',
            'resolve_due_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (Ticket $ticket): void {
            $ticket->forceFill(['number' => sprintf('WT-%06d', $ticket->id)])->saveQuietly();
        });
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), TicketStatus::active())
            // An archived company's tickets wait until it comes back.
            ->whereNotIn($query->qualifyColumn('telco_id'), Telco::withoutGlobalScopes()->where('is_active', false)->select('id'));
    }

    /** Open, on our clock, and past a target. */
    public function scopeLate(Builder $query): void
    {
        $query->active()->where('status', '!=', TicketStatus::WaitingTelco)->where(fn (Builder $q) => $q
            ->where('resolve_due_at', '<', now())
            ->orWhere(fn (Builder $q) => $q->whereNull('first_responded_at')->where('response_due_at', '<', now())));
    }

    /** What we owe the company next, and by when. */
    public function nextDue(): ?CarbonInterface
    {
        if (! $this->status->isActive() || $this->status === TicketStatus::WaitingTelco) {
            return null;
        }

        return $this->first_responded_at ? $this->resolve_due_at : ($this->response_due_at ?? $this->resolve_due_at);
    }

    public function issueType(): BelongsTo
    {
        return $this->belongsTo(IssueType::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id')->withTrashed();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id')->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    /** Who said they were on it, when it was urgent. */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by_id')->withTrashed();
    }

    public function pagerCalls(): HasMany
    {
        return $this->hasMany(PagerCall::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'merged_into_id');
    }

    public function followUpTo(): BelongsTo
    {
        return $this->belongsTo(Ticket::class, 'follow_up_to_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(TicketEvent::class);
    }

    public function reads(): HasMany
    {
        return $this->hasMany(TicketRead::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(MonitorAlert::class);
    }

    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'ticket_watchers');
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(ChangeRequest::class);
    }

    public function outage(): BelongsTo
    {
        return $this->belongsTo(Outage::class);
    }
}
