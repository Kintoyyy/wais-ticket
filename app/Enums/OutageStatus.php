<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum OutageStatus: string implements HasColor, HasLabel
{
    case Investigating = 'investigating';
    case Identified = 'identified';
    case Monitoring = 'monitoring';
    case Resolved = 'resolved';

    public function getLabel(): string
    {
        return match ($this) {
            self::Investigating => 'Investigating',
            self::Identified => 'Cause found',
            self::Monitoring => 'Fixed, watching it',
            self::Resolved => 'Resolved',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Investigating => 'danger',
            self::Identified => 'warning',
            self::Monitoring => 'info',
            self::Resolved => 'success',
        };
    }
}
