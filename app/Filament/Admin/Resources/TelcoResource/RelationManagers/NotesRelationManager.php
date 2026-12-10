<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Enums\NoteCategory;
use App\Filament\Support\Attachments;
use App\Filament\Support\Improve;
use App\Models\TelcoNote;
use App\Services\Support\Notes;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Support\HtmlString;

class NotesRelationManager extends RelationManager
{
    protected static string $relationship = 'notes';

    protected static ?string $title = 'Notes';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-pencil-square';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->hintActions(Improve::actions())->required()->maxLength(255)
                ->aiGuide('A short title that says what the note is about, so it can be found in a list.'),
            Select::make('category')->required()->options(fn () => collect(NoteCategory::cases())
                ->reject(fn (NoteCategory $c) => $c === NoteCategory::Commercial && ! auth()->user()->isSupervisor())
                ->mapWithKeys(fn (NoteCategory $c) => [$c->value => $c->getLabel()])->all()),
            Textarea::make('body')->required()->rows(6)->maxLength(20000)->columnSpanFull()
                ->helperText('Never put passwords here. Link to your password vault instead.')
                ->aiGuide('A note about this company for our technicians, such as how to reach a site, a procedure or a quirk of their network. Short paragraphs or numbered steps, easy to scan during an outage.'),
            Attachments::field('Photos or files')->columnSpanFull()
                ->preventFilePathTampering(allowFilePathUsing: fn (string $file, ?TelcoNote $record) => $record?->attachments()->where('path', $file)->exists() ?? false),
            Toggle::make('is_pinned')->label('Pin as a warning on every ticket')->live(),
            Toggle::make('is_shared')->label('Share with the company'),
            DateTimePicker::make('expires_at')->label('Warning ends')->visible(fn (Get $get) => $get('is_pinned')),
            DatePicker::make('review_on')->label('Review on'),
        ]);
    }

    public function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('body')->hiddenLabel()->columnSpanFull()->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state)))),
            View::make('filament.note-files')->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('note')
            ->columns([
                TextColumn::make('title')->searchable()->wrap()->description(fn (TelcoNote $record) => str($record->body)->limit(120)),
                TextColumn::make('category')->badge()->color('gray'),
                TextColumn::make('attachments_count')->label('Files')->counts('attachments')->formatStateUsing(fn (int $state) => $state ?: '')->icon(fn (int $state) => $state ? 'heroicon-m-paper-clip' : null),
                IconColumn::make('is_pinned')->label('Pinned')->boolean(),
                IconColumn::make('is_shared')->label('Shared')->boolean(),
                TextColumn::make('owner.name')->placeholder('None'),
                TextColumn::make('review_on')->date()->color(fn (TelcoNote $record) => $record->review_on?->isPast() ? 'danger' : null)->placeholder('Not set'),
            ])
            ->headerActions([CreateAction::make()->using(fn (array $data) => $this->save($this->getOwnerRecord()->notes()->make(['owner_id' => auth()->id()]), $data))])
            ->recordActions([
                ViewAction::make()->modalHeading(fn (TelcoNote $record) => $record->title),
                EditAction::make()
                    ->mutateRecordDataUsing(function (array $data, TelcoNote $record): array {
                        $files = $record->attachments()->pluck('name', 'path')->all();

                        return [...$data, 'attachments' => array_keys($files), 'attachment_names' => $files];
                    })
                    ->using(fn (TelcoNote $record, array $data) => $this->save($record, $data)),
                DeleteAction::make(),
            ]);
    }

    /** @param  array<string, mixed>  $data */
    private function save(TelcoNote $note, array $data): TelcoNote
    {
        return app(Notes::class)->save($note, Arr::except($data, ['attachments', 'attachment_names']), Attachments::from($data), auth()->user());
    }
}
