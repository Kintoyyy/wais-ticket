<?php

namespace App\Filament\Portal\Resources;

use App\Enums\ChangeStatus;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource as StaffTicketResource;
use App\Filament\Portal\Resources\TicketResource\Pages;
use App\Filament\Support\Attachments;
use App\Filament\Support\Improve;
use App\Filament\Support\IssueQuestions;
use App\Livewire\TicketConversation;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\Ticket;
use App\Services\Tickets\TicketService;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'number';

    public static function form(Schema $schema): Schema
    {
        $issue = fn (Get $get): ?IssueType => $get('issue_type_id') ? IssueType::find($get('issue_type_id')) : null;
        $types = fn () => IssueType::where('is_active', true)->orderBy('sort');

        return $schema->columns(1)->components([
            Section::make('What is the problem about?')->schema([
                Radio::make('issue_type_id')->hiddenLabel()->required()->live()->validationAttribute('problem')
                    ->options(fn () => $types()->pluck('name', 'id'))
                    ->descriptions(fn () => $types()->whereNotNull('description')->pluck('description', 'id')),
                View::make('filament.out-of-scope')
                    ->viewData(fn (Get $get) => ['message' => $issue($get)?->out_of_scope_message])
                    ->visible(fn (Get $get) => $issue($get)?->in_scope === false),
            ]),
            Section::make('Tell us what is happening')
                ->visible(fn (Get $get) => $issue($get)?->in_scope === true)
                ->schema([
                    ToggleButtons::make('severity')->label('How bad is it?')->required()->inline()
                        ->options(['s1' => 'Everything is down', 's2' => 'Some customers are down', 's3' => 'Slow or unstable', 's4' => 'Just a question or request'])
                        ->colors(['s1' => 'danger', 's2' => 'warning', 's3' => 'info', 's4' => 'gray']),
                    TextInput::make('subject')->hintActions(Improve::actions())->label('Short title')->placeholder('Example: PPPoE users cannot connect')->required()->maxLength(255)
                        ->aiGuide('A short title for a support ticket that says what is not working and where, in under ten words.')->live(onBlur: true),
                    View::make('filament.similar')
                        ->viewData(fn (Get $get) => ['tickets' => filled($get('subject'))
                            ? app(TicketService::class)->similar(auth()->user()->telco_id, $get('issue_type_id'), $get('asset_id'), $get('subject'))
                            : collect()]),
                    Textarea::make('description')->label('What happened?')->placeholder('When did it start? What have you tried?')->required()->rows(4)->maxLength(20000)
                        ->aiGuide('A problem report to our support team: what is not working, since when, which sites, devices or users are affected, and what was already tried. Keep error messages exactly as written.'),
                    StaffTicketResource::deviceSelect(fn () => auth()->user()->telco_id)->label('Which device?')
                        ->helperText('Skip this if it is not listed.')
                        ->visible(fn () => Asset::whereNull('archived_at')->exists()),
                    IssueQuestions::fields(),
                    Attachments::field('Add photos or screenshots'),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'lg' => 3, '2xl' => 4])->components([
            Group::make([
                Section::make()->columns(2)->schema([
                    TextEntry::make('status')->badge()->formatStateUsing(fn (TicketStatus $state) => $state->portalLabel())->color(fn (TicketStatus $state) => $state->portalColor()),
                    TextEntry::make('assignee.name')->label('Handled by')->placeholder('Being assigned'),
                    TextEntry::make('requester.name')->label('Reported by')->placeholder(fn (Ticket $record) => $record->contact_name ?? $record->source->getLabel()),
                    TextEntry::make('created_at')->label('Opened')->since()->dateTimeTooltip(),
                    TextEntry::make('issueType.name')->label('Problem')->placeholder('Not set'),
                    TextEntry::make('asset.name')->label('Device')->visible(fn ($state) => filled($state)),
                ]),
                Section::make('Shared files')->compact()->schema([View::make('filament.shared-files')]),
            ])->extraAttributes(['class' => 'wt-side'])->columnSpan(['lg' => 1])->columnOrder(['default' => 2]),
            Section::make('Your approval is needed')->visible(fn (Ticket $record) => $record->changeRequests()->exists())
                ->heading(fn (Ticket $record) => $record->changeRequests()->where('status', ChangeStatus::Pending)->exists() ? 'Your manager\'s approval is needed' : 'Planned work')
                ->schema([View::make('filament.changes')])->columnSpanFull()->columnOrder(['default' => 0]),
            Group::make([Livewire::make(TicketConversation::class)->key('conversation')])->columnSpan(['lg' => 2, '2xl' => 3])->columnOrder(['default' => 1]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['requester', 'assignee']))
            ->defaultSort('last_activity_at', 'desc')->poll('60s')
            ->emptyStateHeading('No tickets here')->emptyStateDescription('Having a problem? Press "Report a problem".')
            ->columns([
                TextColumn::make('subject')->searchable(['subject', 'number'])->wrap()->weight('medium')
                    ->description(fn (Ticket $record) => collect([$record->number, $record->requester?->name ?? $record->contact_name])->filter()->implode(' · ')),
                TextColumn::make('status')->badge()->formatStateUsing(fn (TicketStatus $state) => $state->portalLabel())->color(fn (TicketStatus $state) => $state->portalColor()),
                TextColumn::make('assignee.name')->label('Handled by')->placeholder('Being assigned')->visibleFrom('md'),
                TextColumn::make('last_activity_at')->label('Last update')->since()->sortable()->visibleFrom('md'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTickets::route('/'),
            'create' => Pages\CreateTicket::route('/create'),
            'view' => Pages\ViewTicket::route('/{record}'),
        ];
    }
}
