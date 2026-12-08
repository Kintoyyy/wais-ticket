<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PaymentStatus: string implements HasColor, HasLabel
{
    case Nothing = 'nothing';
    case Paid = 'paid';
    case Unpaid = 'unpaid';
    case PartlyPaid = 'partly_paid';
    case Overdue = 'overdue';

    public function getLabel(): string
    {
        return match ($this) {
            self::Nothing => 'Nothing yet',
            self::Paid => 'Paid',
            self::Unpaid => 'Not paid yet',
            self::PartlyPaid => 'Partly paid',
            self::Overdue => 'Overdue',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Nothing => 'gray',
            self::Paid => 'success',
            self::Unpaid, self::PartlyPaid => 'warning',
            self::Overdue => 'danger',
        };
    }
}
