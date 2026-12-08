<?php

namespace App\Models;

use App\Enums\Severity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SlaTarget extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'severity' => Severity::class,
            'business_hours' => 'boolean',
        ];
    }

    /** The company's own target, or the default. */
    public static function for(Ticket $ticket): ?self
    {
        return self::where('severity', $ticket->severity)
            ->where(fn (Builder $query) => $query->where('telco_id', $ticket->telco_id)->orWhereNull('telco_id'))
            ->get()
            ->sortByDesc('telco_id')
            ->first();
    }

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }
}
