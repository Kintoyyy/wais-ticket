<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum Severity: string implements HasColor, HasLabel
{
    case S1 = 's1';
    case S2 = 's2';
    case S3 = 's3';
    case S4 = 's4';

    /** Worth waking someone up for. */
    public function isUrgent(): bool
    {
        return in_array($this, [self::S1, self::S2], true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::S1 => 'S1 · Total outage',
            self::S2 => 'S2 · Partial outage',
            self::S3 => 'S3 · Degraded',
            self::S4 => 'S4 · Question or request',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::S1 => 'danger',
            self::S2 => 'warning',
            self::S3 => 'info',
            self::S4 => 'gray',
        };
    }
}
