<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum CloseReason: string implements HasLabel
{
    case Fixed = 'fixed';
    case Recovered = 'recovered';
    case OutOfScope = 'out_of_scope';
    case Duplicate = 'duplicate';
    case NoResponse = 'no_response';

    public function getLabel(): string
    {
        return match ($this) {
            self::Fixed => 'Fixed',
            self::Recovered => 'Recovered on its own',
            self::OutOfScope => 'Out of scope',
            self::Duplicate => 'Duplicate',
            self::NoResponse => 'No response',
        };
    }
}
