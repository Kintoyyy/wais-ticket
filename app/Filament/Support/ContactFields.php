<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

class ContactFields
{
    public const LEVELS = [1 => '1 · First contact', 2 => '2', 3 => '3', 4 => '4 · Last resort'];

    /** @return list<Field> */
    public static function make(): array
    {
        return [
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('position')->maxLength(255),
            Select::make('escalation_level')->label('When to call them')->required()->default(1)->options(self::LEVELS),
            Select::make('preferred_channel')->label('Best way to reach them')->options(array_combine($c = ['Call', 'Viber', 'Messenger', 'Email', 'Telegram'], $c)),
            TextInput::make('phone')->tel()->maxLength(40),
            TextInput::make('email')->email()->maxLength(255),
            TextInput::make('available_hours')->placeholder('Mon to Fri, 8 AM to 5 PM')->maxLength(255),
        ];
    }
}
