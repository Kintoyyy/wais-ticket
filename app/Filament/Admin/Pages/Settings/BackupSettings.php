<?php

namespace App\Filament\Admin\Pages\Settings;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;

class BackupSettings extends SettingsPage
{
    protected static ?string $title = 'Backups';

    protected static ?string $slug = 'backups';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-archive-box-arrow-down';

    protected static ?int $navigationSort = 7;

    protected function fields(): array
    {
        return [
            Section::make('Backups')->description('The database and uploaded files are saved on the server every day.')->columns(2)->schema([
                TextInput::make('support.backup.at')->label('Every day at')->type('time')->required()->rule('date_format:H:i'),
                TextInput::make('support.backup.keep_days')->label('Keep them for')->integer()->minValue(1)->maxValue(365)->required()->suffix('days')->helperText('The newest three are always kept.'),
                $this->secret('support.backup.password', 'Backup password')->minLength(12)->columnSpanFull()
                    ->helperText('Keep a copy in your password vault. Without it, nobody can open the backups. Older backups keep the password they were made with.'),
            ]),
        ];
    }
}
