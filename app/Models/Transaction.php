<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\TransactionType;
use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** One line in a company's account. It can be cancelled, but never changed or deleted. */
class Transaction extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    private const CHANGEABLE = ['voided_at', 'voided_by_id', 'void_reason', 'reminded_on', 'billed_at', 'company_reminded_on', 'receipt_sent_at', 'updated_at'];

    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'method' => PaymentMethod::class,
            'amount' => 'integer',
            'occurred_on' => 'immutable_date',
            'due_on' => 'immutable_date',
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'reminded_on' => 'immutable_date',
            'voided_at' => 'datetime',
            'billed_at' => 'datetime',
            'company_reminded_on' => 'immutable_date',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Transaction $transaction): void {
            if (array_diff(array_keys($transaction->getDirty()), self::CHANGEABLE) || $transaction->getOriginal('voided_at')) {
                throw new LogicException('Money records cannot be changed. Cancel it and add a new one.');
            }
        });

        static::deleting(fn () => throw new LogicException('Money records cannot be deleted. Cancel it instead.'));
    }

    /** In centavos: positive when the company owes more, negative when it owes less. */
    public function signedAmount(): int
    {
        return $this->type->addsToBalance() ? $this->amount : -$this->amount;
    }

    /** Which period it covers, such as "Dec 1 to Dec 31, 2026". */
    public function period(): ?string
    {
        if (! $this->period_start || ! $this->period_end) {
            return null;
        }

        $sameYear = $this->period_start->year === $this->period_end->year;

        return $this->period_start->format($sameYear ? 'M j' : 'M j, Y').' to '.$this->period_end->format('M j, Y');
    }

    public function retainer(): BelongsTo
    {
        return $this->belongsTo(Retainer::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** The bill's number, as printed. */
    public function billNumber(): string
    {
        return sprintf('B-%06d', $this->id);
    }

    /** A payment's receipt number. */
    public function receiptNumber(): string
    {
        return sprintf('R-%06d', $this->id);
    }

    /** What the charge is for, as a bill names it. */
    public function describe(): string
    {
        return match (true) {
            $this->project_id !== null => $this->project->title.($this->note ? ": {$this->note}" : ''),
            $this->retainer_id !== null => $this->retainer->name().($this->period() ? ", {$this->period()}" : ''),
            default => $this->note ?: $this->type->getLabel(),
        };
    }

    /** Which retainer or project it is for, or null for anything owed. */
    public function account(): ?string
    {
        return match (true) {
            $this->project_id !== null => "project:{$this->project_id}",
            $this->retainer_id !== null => "retainer:{$this->retainer_id}",
            default => null,
        };
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by_id')->withTrashed();
    }
}
