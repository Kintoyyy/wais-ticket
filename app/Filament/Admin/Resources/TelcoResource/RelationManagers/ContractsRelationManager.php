<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Models\TelcoContract;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ContractsRelationManager extends RelationManager
{
    protected static string $relationship = 'contracts';

    protected static ?string $title = 'Contract';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-document-check';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(255),
            TextInput::make('support_hours')->maxLength(255),
            Textarea::make('in_scope')->label('What we support')->rows(4),
            Textarea::make('out_of_scope')->label('What we do not support')->rows(4),
            DatePicker::make('starts_on'),
            DatePicker::make('ends_on')->afterOrEqual('starts_on'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('contract')
            ->columns([
                TextColumn::make('title'),
                TextColumn::make('in_scope')->label('We support')->wrap()->limit(150),
                TextColumn::make('out_of_scope')->label('Not supported')->wrap()->limit(150),
                TextColumn::make('support_hours'),
                TextColumn::make('ends_on')->date()->color(fn (TelcoContract $record) => $record->ends_on?->lte(now()->addDays(30)) ? 'danger' : null),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
