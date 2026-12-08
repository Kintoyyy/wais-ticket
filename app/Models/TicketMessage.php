<?php

namespace App\Models;

use App\Events\TicketChanged;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

class TicketMessage extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_internal' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Internal notes must never reach a telco, whichever screen or query asks.
        static::addGlobalScope('telco', function (Builder $query): void {
            if (Auth::user()?->telco_id) {
                $query->where($query->qualifyColumn('is_internal'), false)->whereHas('ticket');
            }
        });

        static::created(fn (TicketMessage $message) => TicketChanged::dispatch($message->ticket_id, (bool) $message->is_internal));
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }
}
