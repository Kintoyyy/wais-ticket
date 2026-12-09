<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MonitorAlert extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'raised_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'cleared_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'is_acknowledged' => 'boolean',
        ];
    }

    /** Still wrong, and nobody has dismissed it. */
    public function scopeUnhandled(Builder $query): void
    {
        $query->whereNotNull('open_key')->whereNull('dismissed_at');
    }

    /** Where to see the device in the company's own LibreNMS. */
    public function librenmsUrl(string $tab = ''): ?string
    {
        return $this->getRelationValue('connection')?->deviceUrl($this->device_id, $tab);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function dismissedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by_id')->withTrashed();
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(LibrenmsConnection::class, 'librenms_connection_id');
    }
}
