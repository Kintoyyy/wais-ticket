<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Models\TelcoContact;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    protected static ?string $title = 'Contacts';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-phone';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('position')->maxLength(255),
            Select::make('escalation_level')->label('Escalation level')->required()->default(1)
                ->options([1 => '1 · First contact', 2 => '2', 3 => '3', 4 => '4 · Last resort']),
            Select::make('preferred_channel')->options(array_combine($c = ['Call', 'Viber', 'Messenger', 'Email', 'Telegram'], $c)),
            TextInput::make('phone')->tel()->maxLength(40),
            TextInput::make('email')->email()->maxLength(255),
            TextInput::make('available_hours')->placeholder('Mon to Fri, 8 AM to 5 PM')->maxLength(255),
            TextInput::make('instructions')->placeholder('Call only for S1')->maxLength(255),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('contact')
            ->defaultSort('escalation_level')
            ->columns([
                TextColumn::make('escalation_level')->label('Level')->badge(),
                TextColumn::make('name')->searchable()->description(fn (TelcoContact $record) => $record->position),
                TextColumn::make('phone')->copyable(),
                TextColumn::make('email')->copyable(),
                TextColumn::make('available_hours'),
                TextColumn::make('instructions')->wrap(),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
