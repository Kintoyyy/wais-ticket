<?php

namespace App\Services\Support;

use App\Enums\Role;
use App\Models\OnCallShift;
use App\Models\User;
use Illuminate\Support\Collection;

class OnCall
{
    /** Whoever is on call now, or the supervisors when nobody is. */
    public function people(): Collection
    {
        $people = OnCallShift::now()->with('user')->get()->pluck('user')->filter(fn (?User $user) => $user?->isStaff() && $user->is_active)->unique('id')->values();

        return $people->isEmpty() ? $this->supervisors() : $people;
    }

    public function supervisors(): Collection
    {
        return User::whereNull('telco_id')->where('is_active', true)->whereIn('role', [Role::Admin, Role::Supervisor])->get();
    }
}
