<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/** A cloudflared tunnel, which carries subdomains to services inside a company's network. */
class CloudflareTunnel extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['remote_config' => 'boolean', 'active_at' => 'datetime'];
    }

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }

    public function hostnames(): HasMany
    {
        return $this->hasMany(CloudflareHostname::class);
    }

    public function isUp(): bool
    {
        return in_array($this->status, ['healthy', 'degraded'], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'healthy' => 'Up',
            'degraded' => 'Partly up',
            'down' => 'Down',
            'inactive' => 'Never connected',
            default => 'Unknown',
        };
    }

    public function statusColor(): string
    {
        return ['healthy' => 'success', 'degraded' => 'warning', 'down' => 'danger'][$this->status] ?? 'gray';
    }

    /** This tunnel in the Cloudflare Zero Trust dashboard. */
    public function dashboardUrl(): ?string
    {
        $account = config('services.cloudflare.account_id') ?: Cache::get('cloudflare.account_id');

        return $account && $this->tunnel_id
            ? "https://one.dash.cloudflare.com/{$account}/networks/tunnels/cfd_tunnel/{$this->tunnel_id}/edit"
            : null;
    }
}
