<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum NoteCategory: string implements HasLabel
{
    case Access = 'access';
    case Procedure = 'procedure';
    case Quirk = 'quirk';
    case Meeting = 'meeting';
    case Commercial = 'commercial';

    public function getLabel(): string
    {
        return match ($this) {
            self::Access => 'Site access',
            self::Procedure => 'Procedure',
            self::Quirk => 'Known quirk',
            self::Meeting => 'Meeting',
            self::Commercial => 'Commercial',
        };
    }
}
