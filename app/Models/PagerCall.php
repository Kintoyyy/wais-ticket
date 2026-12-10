<?php

namespace App\Models;

use Database\Factories\PagerCallFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's phone, ringing about one ticket until it is stopped. */
class PagerCall extends Model
{
    /** @use HasFactory<PagerCallFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $attributes = ['rings' => 0, 'steps_done' => 0];

    protected function casts(): array
    {
        return [
            'next_at' => 'datetime',
            'step_at' => 'datetime',
            'steps_done' => 'integer',
            'stopped_at' => 'datetime',
        ];
    }

    public function scopeCurrent(Builder $query): void
    {
        $query->whereNull('stopped_at');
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
