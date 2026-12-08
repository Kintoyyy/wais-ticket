<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum EmailStatus: string implements HasColor, HasLabel
{
    case Triage = 'triage';
    case Ticketed = 'ticketed';
    case Ignored = 'ignored';

    public function getLabel(): string
    {
        return match ($this) {
            self::Triage => 'Needs sorting',
            self::Ticketed => 'On a ticket',
            self::Ignored => 'Ignored',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Triage => 'warning',
            self::Ticketed => 'success',
            self::Ignored => 'gray',
        };
    }
}
