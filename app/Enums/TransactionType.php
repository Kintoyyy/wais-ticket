<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum TransactionType: string implements HasColor, HasLabel
{
    case Charge = 'charge';
    case Payment = 'payment';
    case Refund = 'refund';
    case Discount = 'discount';

    public function getLabel(): string
    {
        return match ($this) {
            self::Charge => 'Charge',
            self::Payment => 'Payment',
            self::Refund => 'Refund',
            self::Discount => 'Discount or correction',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Charge => 'warning',
            self::Payment => 'success',
            self::Refund, self::Discount => 'gray',
        };
    }

    /** Whether the company owes more because of it. A refund undoes a payment. */
    public function addsToBalance(): bool
    {
        return in_array($this, [self::Charge, self::Refund], true);
    }
}
