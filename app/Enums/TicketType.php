<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TicketType: string implements HasLabel
{
    case Incident = 'incident';
    case Request = 'request';
    case Change = 'change';
    case Problem = 'problem';

    public function getLabel(): string
    {
        return match ($this) {
            self::Incident => 'Incident',
            self::Request => 'Request',
            self::Change => 'Change',
            self::Problem => 'Problem',
        };
    }
}
