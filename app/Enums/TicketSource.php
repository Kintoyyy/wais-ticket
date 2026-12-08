<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum TicketSource: string implements HasLabel
{
    case Portal = 'portal';
    case Phone = 'phone';
    case Messenger = 'messenger';
    case Viber = 'viber';
    case Email = 'email';
    case LibreNms = 'librenms';
    case Staff = 'staff';

    public function getLabel(): string
    {
        return match ($this) {
            self::Portal => 'Portal',
            self::Phone => 'Phone call',
            self::Messenger => 'Messenger',
            self::Viber => 'Viber',
            self::Email => 'Email',
            self::LibreNms => 'LibreNMS',
            self::Staff => 'Logged by staff',
        };
    }
}
