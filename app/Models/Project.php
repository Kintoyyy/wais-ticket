<?php

namespace App\Models;

use App\Enums\TransactionType;
use App\Models\Concerns\BelongsToTelco;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One-time work, such as a server setup or revamp. Paid all at once or in stages, each a charge with its own due date. */
class Project extends Model
{
    use BelongsToTelco, HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'agreed_on' => 'immutable_date',
            'cancelled_at' => 'datetime',
        ];
    }

    /** The stages still in force, earliest due first. */
    public function stages(): HasMany
    {
        return $this->hasMany(Transaction::class)->where('type', TransactionType::Charge)->whereNull('voided_at')->orderBy('due_on')->orderBy('id');
    }

    /** Stages and the payments made for it. */
    public function entries(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /** Who the company pays. Nobody means the business. */
    public function payee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payee_id')->withTrashed();
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id')->withTrashed();
    }
}
