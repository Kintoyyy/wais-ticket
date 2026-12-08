<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum Role: string implements HasLabel
{
    case Admin = 'admin';
    case Supervisor = 'supervisor';
    case Agent = 'agent';
    case TelcoManager = 'telco_manager';
    case TelcoUser = 'telco_user';

    public function isStaff(): bool
    {
        return in_array($this, self::staff(), true);
    }

    /** @return list<self> */
    public static function staff(): array
    {
        return [self::Admin, self::Supervisor, self::Agent];
    }

    /** @return list<self> */
    public static function telco(): array
    {
        return [self::TelcoManager, self::TelcoUser];
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Supervisor => 'Supervisor',
            self::Agent => 'Agent',
            self::TelcoManager => 'Company manager',
            self::TelcoUser => 'Company staff',
        };
    }
}
