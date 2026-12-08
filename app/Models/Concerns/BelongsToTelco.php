<?php

namespace App\Models\Concerns;

use App\Models\Telco;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Keeps telcos apart: a signed-in telco user can only ever read or create
 * their own company's rows. Our staff, jobs and commands are unrestricted.
 */
trait BelongsToTelco
{
    public static function bootBelongsToTelco(): void
    {
        static::addGlobalScope('telco', function (Builder $query): void {
            if ($telcoId = Auth::user()?->telco_id) {
                $query->where($query->qualifyColumn('telco_id'), $telcoId);
            }
        });

        static::creating(function ($model): void {
            if ($telcoId = Auth::user()?->telco_id) {
                $model->telco_id = $telcoId;
            }
        });

        static::updating(function ($model): void {
            $telcoId = Auth::user()?->telco_id;

            if ($telcoId && ((int) $model->getOriginal('telco_id') !== $telcoId || $model->isDirty('telco_id'))) {
                throw new AuthorizationException('This record belongs to another company.');
            }
        });
    }

    public function telco(): BelongsTo
    {
        return $this->belongsTo(Telco::class);
    }
}
