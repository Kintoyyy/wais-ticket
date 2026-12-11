<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibrenmsConnection extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['api_token'];

    protected $attributes = [
        'is_enabled' => true,
        'allow_http' => false,
        'hold_minutes' => 5,
        'recovery_minutes' => 10,
        'mass_outage_devices' => 10,
    ];

    protected function casts(): array
    {
        return [
            'api_token' => 'encrypted',
            'allow_http' => 'boolean',
            'is_enabled' => 'boolean',
            'devices_synced_at' => 'datetime',
            'last_success_at' => 'datetime',
            'failing_since' => 'datetime',
            'failure_notified_at' => 'datetime',
        ];
    }

    /** Switched on, for a company we still support. */
    public function scopeMonitored(Builder $query): void
    {
        $query->where('is_enabled', true)->whereHas('telco', fn (Builder $q) => $q->where('is_active', true));
    }

    public function isMonitored(): bool
    {
        return $this->is_enabled && $this->telco->is_active;
    }

    /** @param  string  $tab  Such as "graphs", "logs" or "alerts". */
    public function deviceUrl(int $deviceId, string $tab = ''): string
    {
        return rtrim(rtrim($this->base_url, '/')."/device/{$deviceId}/{$tab}", '/');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(MonitorAlert::class);
    }
}
