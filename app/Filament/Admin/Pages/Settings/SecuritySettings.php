<?php

namespace App\Filament\Admin\Pages\Settings;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;

class SecuritySettings extends SettingsPage
{
    protected static ?string $title = 'Security';

    protected static ?string $slug = 'security';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-lock-closed';

    protected static ?int $navigationSort = 6;

    protected function fields(): array
    {
        return [
            Section::make('Signing in')->columns(2)->schema([
                Toggle::make('app.require_staff_mfa')->label('Our team must use two-step sign-in')->columnSpanFull()
                    ->helperText('They enter a code from an app on their phone as well as their password. When this is off, it is optional: each person can still turn it on from their profile. When on, anyone who hasn\'t set it up is asked to on their next page.'),
                TextInput::make('support.passwords.min')->label('Shortest password allowed')->integer()->minValue(8)->maxValue(64)->required()->suffix('characters')
                    ->helperText('Applies the next time someone chooses one.'),
                TextInput::make('support.passwords.temporary_days')->label('A temporary password works for')->integer()->minValue(1)->maxValue(30)->required()->suffix('days'),
            ]),
            Section::make('Audit log')->schema([
                TextInput::make('support.audit.keep_days')->label('Keep what people did for')->integer()->minValue(30)->maxValue(3650)->required()->suffix('days')
                    ->helperText('Older entries are removed each night. Admins read it under Manage, Audit log.'),
            ]),
        ];
    }
}
