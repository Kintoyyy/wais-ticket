<?php

namespace App\Models;

use App\Events\TicketChanged;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

class TicketEvent extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public const UPDATED_AT = null;

    private const SHOWN_TO_TELCOS = ['created', 'status_changed'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(fn (TicketEvent $event) => TicketChanged::dispatch($event->ticket_id, ! in_array($event->type, self::SHOWN_TO_TELCOS, true)));

        // History records internal activity, so telcos see only some of it.
        static::addGlobalScope('telco', function (Builder $query): void {
            if (Auth::user()?->telco_id) {
                $query->whereIn('type', self::SHOWN_TO_TELCOS)->whereHas('ticket');
            }
        });
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
