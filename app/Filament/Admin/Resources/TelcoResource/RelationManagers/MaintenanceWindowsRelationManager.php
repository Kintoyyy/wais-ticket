<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Support\Improve;
use App\Models\MaintenanceWindow;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class MaintenanceWindowsRelationManager extends RelationManager
{
    protected static string $relationship = 'maintenanceWindows';

    protected static ?string $title = 'Maintenance';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-wrench-screwdriver';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->hintActions(Improve::actions())->required()->maxLength(255)
                ->aiGuide('A short title for planned work: what is being done and to which devices.'),
            TextInput::make('approved_by')->maxLength(255),
            DateTimePicker::make('starts_at')->required()->seconds(false),
            DateTimePicker::make('ends_at')->required()->seconds(false)->after('starts_at'),
            Textarea::make('details')->rows(3)->columnSpanFull()
                ->aiGuide('What work is planned, which sites, devices or services it affects, and what users will notice and for how long.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('maintenance window')
            ->defaultSort('starts_at', 'desc')
            ->columns([
                TextColumn::make('title')->description(fn (MaintenanceWindow $record) => $record->details)->wrap(),
                TextColumn::make('starts_at')->dateTime(),
                TextColumn::make('ends_at')->dateTime(),
                TextColumn::make('approved_by'),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
