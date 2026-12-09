<?php

namespace App\Filament\Auth;

use App\Filament\Support\RingPhone;
use Filament\Auth\Pages\EditProfile;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;

class StaffProfile extends EditProfile
{
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getFormContentComponent(),
            RingPhone::section(),
            ...Arr::wrap($this->getMultiFactorAuthenticationContentComponent()),
        ]);
    }
}
