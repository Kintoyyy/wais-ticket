<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\TransactionType;
use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What a company has agreed to pay regularly, to one of our team or to the business. A company may have several. */
class Retainer extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'cycle' => BillingCycle::class,
            'due_day' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'included_hours' => 'integer',
            'split' => 'array',
        ];
    }

    public function charges(): HasMany
    {
        return $this->hasMany(Transaction::class)->where('type', TransactionType::Charge);
    }

    /** Charges and the payments made for it. */
    public function entries(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** Who the company pays. Nobody means the business. */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payee_id')->withTrashed();
    }

    /** Such as "Kent's retainer" or "Monthly retainer". */
    public function name(): string
    {
        return $this->title ?: ($this->payee ? "{$this->payee->name}'s retainer" : "{$this->cycle->getLabel()} retainer");
    }
}
