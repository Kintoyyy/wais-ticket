<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;

class ContactFields
{
    public const LEVELS = [1 => '1 · First contact', 2 => '2', 3 => '3', 4 => '4 · Last resort'];

    /** Only Facebook's own addresses, so the link can't lead somewhere else. */
    public const MESSENGER = '#^(https://)?((www|m|web)\.)?(facebook\.com|fb\.com|messenger\.com|m\.me)/[^\s<>"]+$#i';

    public static function messengerField(): TextInput
    {
        return TextInput::make('messenger')->label('Messenger or Facebook link')->maxLength(255)->placeholder('https://m.me/their.name')
            ->regex(self::MESSENGER)->validationMessages(['regex' => 'Paste their Messenger or Facebook link, like https://m.me/their.name'])
            // People often paste it without the https.
            ->dehydrateStateUsing(fn (?string $state): ?string => blank($state) ? null : (str_starts_with(strtolower(trim($state)), 'https://') ? trim($state) : 'https://'.trim($state)));
    }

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
            self::messengerField(),
            TextInput::make('available_hours')->placeholder('Mon to Fri, 8 AM to 5 PM')->maxLength(255),
        ];
    }
}
