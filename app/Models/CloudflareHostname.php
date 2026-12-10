<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A subdomain: one DNS record, and the tunnel and service behind it when it goes through one. */
class CloudflareHostname extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['proxied' => 'boolean', 'telco_picked' => 'boolean'];
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(CloudflareZone::class, 'cloudflare_zone_id');
    }

    public function tunnel(): BelongsTo
    {
        return $this->belongsTo(CloudflareTunnel::class, 'cloudflare_tunnel_id');
    }

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }

    /** Where to open it. Wildcards and mail-only records have no page. */
    public function url(): ?string
    {
        return ! str_contains($this->name, '*') && in_array($this->type, ['A', 'AAAA', 'CNAME'], true) ? "https://{$this->name}" : null;
    }

    /** Where it really goes: the tunnel's service, or what the record points at. */
    public function target(): ?string
    {
        return $this->service ?? ($this->cloudflare_tunnel_id ? null : $this->content);
    }

    /** Follows its tunnel's company, then its domain's, unless someone picked one. */
    public static function refreshCompanies(): void
    {
        self::where('telco_picked', false)->with(['tunnel', 'zone'])->get()->each(function (self $hostname): void {
            $telcoId = $hostname->tunnel?->telco_id ?? $hostname->zone?->telco_id;

            if ($hostname->telco_id !== $telcoId) {
                $hostname->update(['telco_id' => $telcoId]);
            }
        });
    }
}
