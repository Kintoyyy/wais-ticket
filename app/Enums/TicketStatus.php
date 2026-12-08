<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum TicketStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Open = 'open';
    case InProgress = 'in_progress';
    case WaitingTelco = 'waiting_telco';
    case WaitingVendor = 'waiting_vendor';
    case Resolved = 'resolved';
    case Closed = 'closed';

    /** @return list<self> */
    public static function active(): array
    {
        return [self::New, self::Open, self::InProgress, self::WaitingTelco, self::WaitingVendor];
    }

    public function isActive(): bool
    {
        return in_array($this, self::active(), true);
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::New => 'New',
            self::Open => 'Open',
            self::InProgress => 'In progress',
            self::WaitingTelco => 'Waiting on telco',
            self::WaitingVendor => 'Waiting on vendor',
            self::Resolved => 'Resolved',
            self::Closed => 'Closed',
        };
    }

    /** Wording for the company's own staff. */
    public function portalLabel(): string
    {
        return match ($this) {
            self::New => 'Received',
            self::WaitingTelco => 'Needs your reply',
            self::WaitingVendor => 'Waiting on a provider',
            default => $this->getLabel(),
        };
    }

    public function portalColor(): string
    {
        return $this === self::New ? 'info' : $this->getColor();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'danger',
            self::Open, self::InProgress => 'info',
            self::WaitingTelco, self::WaitingVendor => 'warning',
            self::Resolved => 'success',
            self::Closed => 'gray',
        };
    }
}
