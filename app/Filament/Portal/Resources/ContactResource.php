<?php

namespace App\Filament\Portal\Resources;

use App\Filament\Portal\Resources\ContactResource\Pages;
use App\Filament\Support\ContactFields;
use App\Models\TelcoContact;
use App\Services\Companies\ContactRemoval;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

/** Where a company's manager says whom we should call. Our own instructions about each person stay with us. */
class ContactResource extends Resource
{
    protected static ?string $model = TelcoContact::class;

    protected static ?string $modelLabel = 'contact';

    protected static ?string $slug = 'contacts';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-phone';

    protected static ?int $navigationSort = 4;

    public static function form(Schema $schema): Schema
    {
        return $schema->components(ContactFields::make());
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('escalation_level')
            ->emptyStateHeading('No contacts yet')->emptyStateDescription('Add the people we should call when something is urgent.')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (TelcoContact $record) => $record->position),
                TextColumn::make('request')->label('')->badge()->color('warning')->state(fn (TelcoContact $record) => $record->delete_asked_at ? 'Asked to delete' : null),
                TextColumn::make('escalation_level')->label('When to call')->visibleFrom('md')->badge()->color('gray')->formatStateUsing(fn (int $state) => ContactFields::LEVELS[$state] ?? $state),
                TextColumn::make('phone')->visibleFrom('md'),
                TextColumn::make('email')->visibleFrom('lg'),
                TextColumn::make('messenger')->label('Messenger')->visibleFrom('lg')->placeholder('–')
                    ->formatStateUsing(fn () => 'Open')->url(fn (TelcoContact $record) => preg_match(ContactFields::MESSENGER, (string) $record->messenger) ? $record->messenger : null, shouldOpenInNewTab: true)->color('primary'),
                TextColumn::make('available_hours')->label('Hours')->visibleFrom('lg'),
            ])
            ->recordActions([
                // Otherwise the whole record goes to the browser.
                EditAction::make()->iconButton()->mutateRecordDataUsing(fn (array $data) => Arr::except($data, 'instructions')),
                Action::make('askToDelete')->label('Ask to delete')->icon('heroicon-m-trash')->color('danger')->iconButton()->tooltip('Ask to delete')
                    ->visible(fn (TelcoContact $record) => auth()->user()->can('askToDelete', $record))
                    ->modalHeading(fn (TelcoContact $record) => "Ask us to delete {$record->name}?")->modalDescription('We check first, so we don\'t lose someone we may need to call.')
                    ->modalSubmitActionLabel('Ask to delete')->modalWidth('md')
                    ->schema([TextInput::make('reason')->label('Why? (optional)')->maxLength(255)])
                    ->action(function (array $data, TelcoContact $record): void {
                        app(ContactRemoval::class)->ask($record, $data['reason'] ?? null, auth()->user());
                        Notification::make()->success()->title('We got your request')->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ManageContacts::route('/')];
    }
}
