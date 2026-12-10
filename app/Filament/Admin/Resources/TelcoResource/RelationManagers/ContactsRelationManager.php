<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Support\ContactFields;
use App\Filament\Support\Improve;
use App\Models\TelcoContact;
use App\Services\Companies\ContactRemoval;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ContactsRelationManager extends RelationManager
{
    protected static string $relationship = 'contacts';

    protected static ?string $title = 'Contacts';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-users';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            ...ContactFields::make(),
            // The company's manager edits the rest too, but never sees this.
            TextInput::make('instructions')->hintActions(Improve::actions())->placeholder('Call only for S1')->maxLength(255)->helperText('Only we see this.')
                ->aiGuide('A short rule for our team on when and how to contact this person.'),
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
                TextColumn::make('request')->label('')->badge()->color('warning')->state(fn (TelcoContact $record) => $record->delete_asked_at ? 'Asked to delete' : null)
                    ->tooltip(fn (TelcoContact $record) => collect([$record->deleteAskedBy?->name, $record->delete_reason])->filter()->implode(': ')),
                TextColumn::make('phone')->copyable(),
                TextColumn::make('email')->copyable(),
                TextColumn::make('messenger')->label('Messenger')->visibleFrom('lg')->placeholder('–')
                    ->formatStateUsing(fn () => 'Open')->url(fn (TelcoContact $record) => preg_match(ContactFields::MESSENGER, (string) $record->messenger) ? $record->messenger : null, shouldOpenInNewTab: true)->color('primary'),
                TextColumn::make('available_hours'),
                TextColumn::make('instructions')->wrap(),
            ])
            ->headerActions([CreateAction::make()])
            ->recordActions([
                EditAction::make(),
                Action::make('keep')->label('Keep')->icon('heroicon-m-check')->color('gray')->requiresConfirmation()
                    ->modalDescription('Their manager asked us to delete this contact. We tell them you kept it.')
                    ->visible(fn (TelcoContact $record) => $record->delete_asked_at && auth()->user()->can('delete', $record))
                    ->action(fn (TelcoContact $record) => app(ContactRemoval::class)->keep($record, auth()->user())),
                DeleteAction::make()->using(fn (TelcoContact $record) => app(ContactRemoval::class)->delete($record, auth()->user())),
            ]);
    }
}
