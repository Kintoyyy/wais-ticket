<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class Telco extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'show_billing' => 'boolean',
            'email_bills' => 'boolean',
            'bill_days_before' => 'integer',
            'upstreams' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope('telco', function (Builder $query): void {
            if ($telcoId = Auth::user()?->telco_id) {
                $query->whereKey($telcoId);
            }
        });
    }

    public function accountManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'account_manager_id');
    }

    /** Who on our team gets this company's new tickets. */
    public function defaultAssignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'default_assignee_id');
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(TelcoContact::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(TelcoContract::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(TelcoNote::class);
    }

    public function maintenanceWindows(): HasMany
    {
        return $this->hasMany(MaintenanceWindow::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function monitorAlerts(): HasMany
    {
        return $this->hasMany(MonitorAlert::class);
    }

    public function librenmsConnection(): HasOne
    {
        return $this->hasOne(LibrenmsConnection::class);
    }

    public function toolConnections(): HasMany
    {
        return $this->hasMany(ToolConnection::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(MonthlyReport::class);
    }

    public function retainers(): HasMany
    {
        return $this->hasMany(Retainer::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function paymentSubmissions(): HasMany
    {
        return $this->hasMany(PaymentSubmission::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** Something staff must know before touching this company's equipment. */
    public function hasWarnings(): bool
    {
        return $this->notes()->warnings()->exists()
            || $this->maintenanceWindows()->where('starts_at', '<=', now())->where('ends_at', '>=', now())->exists();
    }

    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('public')->url($this->logo_path) : null;
    }

    public function cloudflareHostnames(): HasMany
    {
        return $this->hasMany(CloudflareHostname::class);
    }

    public function cloudflareTunnels(): HasMany
    {
        return $this->hasMany(CloudflareTunnel::class);
    }
}
