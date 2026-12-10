<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/** A domain in our Cloudflare account. */
class CloudflareZone extends Model
{
    protected $guarded = ['id'];

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }

    public function hostnames(): HasMany
    {
        return $this->hasMany(CloudflareHostname::class);
    }

    /** Its DNS records in the Cloudflare dashboard. */
    public function dashboardUrl(): ?string
    {
        $account = config('services.cloudflare.account_id') ?: Cache::get('cloudflare.account_id');

        return $account ? "https://dash.cloudflare.com/{$account}/{$this->name}/dns/records" : null;
    }
}
