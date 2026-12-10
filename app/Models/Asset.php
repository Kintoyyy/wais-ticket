<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Asset extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    /** LibreNMS OS names for the devices we support. */
    public const IN_SCOPE_OS = [
        'routeros', 'swos', 'linux', 'proxmox', 'vmware-esxi', 'vmware-vcsa', 'windows', 'freebsd', 'truenas',
    ];

    protected function casts(): array
    {
        return [
            'is_up' => 'boolean',
            'in_scope' => 'boolean',
            'archived_at' => 'datetime',
        ];
    }

    /** We support MikroTik, VMs and services; OLTs, radios and other physical gear are not ours. */
    public function isInScope(): bool
    {
        return $this->in_scope ?? in_array($this->os, self::IN_SCOPE_OS, true);
    }

    /** Where to see it in the company's own LibreNMS. Inside a model, $this->connection is the database's. */
    /**
     * Everything that helps find the device: its name, its own name and description from LibreNMS, and its address.
     * Such as "Core router · CCR-BULI, Buli core (core.isp.ph, 10.37.0.13)".
     */
    public function traceName(): string
    {
        $also = collect([$this->sys_name, $this->description])->filter()->reject(fn ($value) => $value === $this->name || $value === $this->ip || $value === $this->hostname)->unique();
        $address = collect([$this->hostname, $this->ip])->filter()->reject(fn ($value) => $value === $this->name)->unique();

        return $this->name.($also->isNotEmpty() ? ' · '.$also->implode(', ') : '').($address->isNotEmpty() ? ' ('.$address->implode(', ').')' : '');
    }

    public function librenmsUrl(string $tab = ''): ?string
    {
        return $this->librenms_device_id ? $this->getRelationValue('connection')?->deviceUrl($this->librenms_device_id, $tab) : null;
    }

    /** Can we ask LibreNMS about it right now? */
    public function hasLiveMonitoring(): bool
    {
        return $this->librenms_device_id && ! $this->archived_at && $this->getRelationValue('connection')?->isMonitored();
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'parent_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(LibrenmsConnection::class, 'librenms_connection_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(MonitorAlert::class);
    }
}
