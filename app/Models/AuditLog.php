<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

/** One thing someone did: a change to a record, a sign-in, a deletion. It can't be changed afterwards. */
class AuditLog extends Model
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The audit log cannot be changed.'));
    }

    protected function casts(): array
    {
        return ['changes' => 'array', 'created_at' => 'datetime'];
    }

    /** What kind of record it is, in the words used on screen. */
    public function kind(): ?string
    {
        return match ($this->subject_type) {
            null => null,
            'Telco' => 'Company',
            'Asset' => 'Device',
            'Site' => 'Location',
            'TelcoContact' => 'Contact',
            'TelcoContract' => 'Contract',
            'TelcoNote' => 'Note',
            'Transaction' => 'Billing entry',
            'PaymentSubmission' => 'Proof of payment',
            'User' => 'Person',
            default => Str::headline($this->subject_type),
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(max(30, (int) config('support.audit.keep_days'))));
    }
}
