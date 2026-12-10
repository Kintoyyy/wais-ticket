<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Support\Improve;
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

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->hintActions(Improve::actions())->required()->maxLength(255)
                ->aiGuide('A short name for the support contract, in title case. No company name, since the contract is already on its page.'),
            TextInput::make('support_hours')->maxLength(255),
            Textarea::make('in_scope')->label('What we support')->rows(4)
                ->aiGuide('The equipment, systems and services this contract covers. A list with one item per line, each starting with "- ". Keep each item short. Split a sentence that lists several things into one item each.'),
            Textarea::make('out_of_scope')->label('What we do not support')->rows(4)
                ->aiGuide('The problems, equipment and work this contract does not cover. A list with one item per line, each starting with "- ". Keep each item short. Split a sentence that lists several things into one item each.'),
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
