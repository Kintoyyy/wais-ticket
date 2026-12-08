<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Enums\NoteCategory;
use App\Models\TelcoNote;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class NotesRelationManager extends RelationManager
{
    protected static string $relationship = 'notes';

    protected static ?string $title = 'Notes';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-document-text';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(255),
            Select::make('category')->required()->options(fn () => collect(NoteCategory::cases())
                ->reject(fn (NoteCategory $c) => $c === NoteCategory::Commercial && ! auth()->user()->isSupervisor())
                ->mapWithKeys(fn (NoteCategory $c) => [$c->value => $c->getLabel()])->all()),
            Textarea::make('body')->required()->rows(6)->maxLength(20000)->columnSpanFull()
                ->helperText('Never put passwords here. Link to your password vault instead.'),
            Toggle::make('is_pinned')->label('Pin as a warning on every ticket')->live(),
            Toggle::make('is_shared')->label('Share with the company'),
            DateTimePicker::make('expires_at')->label('Warning ends')->visible(fn (Get $get) => $get('is_pinned')),
            DatePicker::make('review_on')->label('Review on'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('note')
            ->columns([
                TextColumn::make('title')->searchable()->wrap()->description(fn (TelcoNote $record) => str($record->body)->limit(120)),
                TextColumn::make('category')->badge()->color('gray'),
                IconColumn::make('is_pinned')->label('Pinned')->boolean(),
                IconColumn::make('is_shared')->label('Shared')->boolean(),
                TextColumn::make('owner.name')->placeholder('None'),
                TextColumn::make('review_on')->date()->color(fn (TelcoNote $record) => $record->review_on?->isPast() ? 'danger' : null)->placeholder('Not set'),
            ])
            ->headerActions([CreateAction::make()->mutateDataUsing(fn (array $data) => [...$data, 'owner_id' => auth()->id()])])
            ->recordActions([EditAction::make(), DeleteAction::make()]);
    }
}
