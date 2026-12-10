<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Proof of payment a company sent. It counts once an admin accepts it, which records the payment. */
class PaymentSubmission extends Model
{
    use BelongsToTelco;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'paid_on' => 'immutable_date',
            'method' => PaymentMethod::class,
            'reviewed_at' => 'datetime',
        ];
    }

    public function retainer(): BelongsTo
    {
        return $this->belongsTo(Retainer::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_id')->withTrashed();
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id')->withTrashed();
    }

    /** What it pays for, as the company chose it. */
    public function forWhat(): string
    {
        return $this->project?->title ?? $this->retainer?->name() ?? 'Anything owed';
    }
}
