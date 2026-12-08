<?php

namespace App\Services\Companies;

use App\Models\Telco;
use App\Models\User;
use App\Services\Billing\Ledger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Puts away a company we no longer support. Its people lose access, and its tickets, alerts and charges pause.
 * Nothing is deleted, so it can come back.
 */
class CompanyArchive
{
    public function __construct(private Ledger $ledger) {}

    public function archive(Telco $telco, User $actor): void
    {
        $this->authorize($telco, $actor);

        DB::transaction(function () use ($telco): void {
            $telco->update(['is_active' => false]);
            $people = $telco->users()->where('is_active', true);
            DB::table('sessions')->whereIn('user_id', $people->pluck('id'))->delete();
            $people->update(['is_active' => false, 'disabled_with_company' => true, 'remember_token' => null]);
        });
    }

    public function restore(Telco $telco, User $actor): void
    {
        $this->authorize($telco, $actor);

        DB::transaction(function () use ($telco): void {
            $telco->update(['is_active' => true]);
            $telco->users()->where('disabled_with_company', true)->update(['is_active' => true, 'disabled_with_company' => false]);

            if ($telco->retainer) {
                $this->ledger->skipMissed($telco->retainer);
            }
        });
    }

    private function authorize(Telco $telco, User $actor): void
    {
        if ($actor->cannot('archive', $telco)) {
            throw new AuthorizationException;
        }
    }
}
