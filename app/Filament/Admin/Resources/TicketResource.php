<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource\Pages;
use App\Filament\Support\Attachments;
use App\Filament\Support\Improve;
use App\Filament\Support\IssueQuestions;
use App\Livewire\AiHelp;
use App\Livewire\ConfigHistory;
use App\Livewire\DeviceHealth;
use App\Livewire\DevicePanel;
use App\Livewire\TicketConversation;
use App\Livewire\TicketTimeline;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\ToolConnection;
use App\Services\Ai\Assistant;
use App\Services\Pager\Pager;
use App\Services\Reports\MonthlyReports;
use App\Services\Tickets\TicketService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;

class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-ticket';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'subject', 'telco_reference', 'vendor_reference'];
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) (Ticket::active()->where('assignee_id', auth()->id())->count() ?: '') ?: null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Who and what')->columns(2)->schema([
                ToggleButtons::make('source')->label('How did they reach us?')->inline()->required()->default('phone')->columnSpanFull()
                    ->options(collect([TicketSource::Phone, TicketSource::Messenger, TicketSource::Viber, TicketSource::Email, TicketSource::Staff])
                        ->mapWithKeys(fn (TicketSource $s) => [$s->value => $s->getLabel()])->all()),
                Select::make('telco_id')->label('Company')->required()->searchable()->live()
                    ->options(fn () => Telco::where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                TextInput::make('contact_name')->label('Who reported it')->maxLength(255),
                Select::make('issue_type_id')->label('Issue')->required()->live()
                    ->options(fn () => IssueType::where('is_active', true)->where('in_scope', true)->orderBy('sort')->pluck('name', 'id')),
                Select::make('severity')->options(Severity::class)->placeholder('Use the default for this issue'),
            ]),
            Section::make('Details')->columns(2)->schema([
                TextInput::make('subject')->hintActions(Improve::actions())->required()->maxLength(255)->columnSpanFull()
                    ->aiGuide('A short title for the ticket that says what is not working and where, in under ten words.'),
                Textarea::make('description')->label('What happened? Paste the chat message here.')->required()->rows(5)->maxLength(20000)->columnSpanFull()
                    ->aiGuide('A problem a company reported, often pasted from a chat. Turn it into a clear report: what is not working, since when, which sites, devices or users are affected, and what was already tried. Keep their own words where they matter, such as error messages.'),
                self::deviceSelect(fn (Get $get) => $get('telco_id')),
                TextInput::make('telco_reference')->label("Company's own reference")->maxLength(255),
                IssueQuestions::fields()->columnSpanFull(),
                Attachments::field()->columnSpanFull(),
            ]),
        ]);
    }

    public static function deviceSelect(\Closure $telcoId): Select
    {
        $options = function (Select $component, ?string $search = null) use ($telcoId): array {
            $id = $component->evaluate($telcoId);

            return $id ? Asset::where('telco_id', $id)->whereNull('archived_at')
                ->when($search, fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")->orWhere('ip', 'like', "%{$search}%")))
                ->orderBy('name')->limit(50)->pluck('name', 'id')->all() : [];
        };

        return Select::make('asset_id')->label('Device')->searchable()->live()
            ->options(fn (Select $component) => $options($component))
            ->getSearchResultsUsing(fn (Select $component, string $search) => $options($component, $search))
            ->getOptionLabelUsing(fn ($value) => Asset::find($value)?->name);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(['default' => 1, 'lg' => 3, '2xl' => 4])->components([
            Group::make([
                View::make('filament.pager')->visible(fn (Ticket $record) => Pager::isWaiting($record)),
                View::make('filament.warnings')->visible(fn (Ticket $record) => $record->telco->hasWarnings()),
                Livewire::make(TicketConversation::class)->key('conversation'),
            ])->columnSpan(['lg' => 2, '2xl' => 3]),
            Group::make([
                Section::make('Summary')->compact()->collapsible()->visible(fn () => Assistant::enabled())->schema([Livewire::make(AiHelp::class)->key('ai')]),
                Section::make('Shared files')->compact()->collapsible()->schema([View::make('filament.shared-files')]),
                Section::make('Ticket')->columns(2)->schema([
                    TextEntry::make('status')->badge(),
                    TextEntry::make('severity')->badge(),
                    TextEntry::make('telco.name')->label('Company')->url(fn (Ticket $record) => TelcoResource::getUrl('view', ['record' => $record->telco_id])),
                    TextEntry::make('issueType.name')->label('Issue')->placeholder('Not set'),
                    TextEntry::make('assignee.name')->label('Assigned to')->placeholder('Nobody yet'),
                    TextEntry::make('team.name')->label('Team')->placeholder('None'),
                    TextEntry::make('requester.name')->label('Reported by')->placeholder(fn (Ticket $record) => $record->contact_name ?? 'Not recorded'),
                    TextEntry::make('created_at')->label('Opened')->since()->dateTimeTooltip(),
                    TextEntry::make('due')->label(fn (Ticket $record) => $record->first_responded_at ? 'Fix due' : 'Reply due')->since()->dateTimeTooltip()
                        ->state(fn (Ticket $record) => $record->nextDue())->visible(fn (Ticket $record) => $record->nextDue() !== null)
                        ->color(fn (Ticket $record) => $record->nextDue()?->isPast() ? 'danger' : null),
                    TextEntry::make('acknowledgedBy.name')->label('Acknowledged by')->visible(fn (Ticket $record) => $record->acknowledged_at && $record->pagerCalls()->exists())
                        ->helperText(fn (Ticket $record) => $record->acknowledged_at?->timezone(config('app.display_timezone'))->format('M j, g:i A')),
                    TextEntry::make('time')->label('Time spent')->state(fn (Ticket $record) => MonthlyReports::duration((int) $record->timeEntries()->sum('minutes')))
                        ->visible(fn (Ticket $record) => $record->timeEntries()->exists()),
                    TextEntry::make('rating')->label('Their rating')->formatStateUsing(fn (int $state) => str_repeat('★', $state).str_repeat('☆', 5 - $state))->visible(fn ($state) => filled($state))
                        ->helperText(fn (Ticket $record) => $record->rating_comment),
                    TextEntry::make('outage.title')->label('Part of outage')->visible(fn ($state) => filled($state))
                        ->url(fn (Ticket $record) => OutageResource::getUrl('view', ['record' => $record->outage_id])),
                    TextEntry::make('telco_reference')->label('Their reference')->visible(fn ($state) => filled($state)),
                    TextEntry::make('vendor_reference')->label('Vendor ticket')->visible(fn ($state) => filled($state)),
                    TextEntry::make('close_reason')->label('Outcome')->visible(fn ($state) => filled($state)),
                    TextEntry::make('resolution')->label('What fixed it')->helperText('Only we see this.')->columnSpanFull()->visible(fn ($state) => filled($state))
                        ->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state)))),
                    TextEntry::make('followUpTo.number')->label('Follow-up to')->visible(fn ($state) => filled($state)),
                ]),
                Section::make('Timeline')->icon('heroicon-o-clock')->compact()->collapsible()->schema([Livewire::make(TicketTimeline::class)->key('timeline')]),
                Section::make('Work needing approval')->visible(fn (Ticket $record) => $record->changeRequests()->exists())->schema([View::make('filament.changes')]),
                Section::make('Device')->visible(fn (Ticket $record) => $record->asset_id !== null)->schema([
                    Livewire::make(DevicePanel::class)->key('device'),
                    Livewire::make(DeviceHealth::class)->key('health'),
                ]),
                Section::make('Past problems with this device')->collapsible()->visible(fn (Ticket $record) => $record->asset_id !== null)
                    ->schema([View::make('filament.past-problems')]),
                Section::make('Config changes')->schema([Livewire::make(ConfigHistory::class)->key('config')])
                    ->visible(fn (Ticket $record) => in_array($record->asset?->os, ['routeros', 'swos'], true)
                        || ($record->asset_id && ToolConnection::where(['telco_id' => $record->telco_id, 'kind' => ToolConnection::OXIDIZED])->exists())),
                Section::make('Who to call')->collapsible()->schema([View::make('filament.contacts')]),
            ])->extraAttributes(['class' => 'wt-side'])->columnSpan(['lg' => 1]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['telco', 'assignee', 'issueType']))
            ->defaultSort(fn (Builder $query) => $query->orderBy('severity')->orderByDesc('last_activity_at'))
            ->poll('30s')
            ->columns([
                // Number and company sit under the subject so the list fits on a phone.
                TextColumn::make('subject')->searchable(['subject', 'number'])->limit(60)->wrap()->weight('medium')
                    ->description(fn (Ticket $record) => collect([$record->telco->code, $record->number, $record->issueType?->name])->filter()->implode(' · ')),
                TextColumn::make('severity')->badge()->formatStateUsing(fn (Severity $state) => strtoupper($state->value))->tooltip(fn (Severity $state) => $state->getLabel()),
                TextColumn::make('status')->badge(),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('Nobody yet')->visibleFrom('md'),
                TextColumn::make('due')->label('Due')->state(fn (Ticket $record) => $record->nextDue())->since()->dateTimeTooltip()->placeholder('')->visibleFrom('lg')
                    ->color(fn (Ticket $record) => $record->nextDue()?->isPast() ? 'danger' : null),
                TextColumn::make('last_activity_at')->label('Last activity')->since()->dateTimeTooltip()->sortable()->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('telco_id')->label('Company')->relationship('telco', 'name')->searchable()->preload(),
                SelectFilter::make('status')->options(TicketStatus::class)->multiple(),
                SelectFilter::make('severity')->options(Severity::class),
                SelectFilter::make('issue_type_id')->label('Issue')->relationship('issueType', 'name'),
            ])
            ->toolbarActions([
                self::deleteAction(BulkAction::make('delete'))
                    ->label('Delete selected')
                    ->modalDescription('These tickets, with their messages, files and history, are removed for good. This cannot be undone. Real tickets should be closed instead; this is for clearing out tests.')
                    ->action(function (Collection $records): void {
                        $records->each(fn (Ticket $ticket) => app(TicketService::class)->delete($ticket, auth()->user()));
                        Notification::make()->success()->title(trans_choice('{1} 1 ticket deleted|[2,*] :count tickets deleted', $records->count()))->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    /**
     * Deleting asks for the admin's own password, so a ticket can't vanish from an unlocked screen.
     *
     * @template T of Action
     *
     * @param  T  $action
     * @return T
     */
    public static function deleteAction(Action $action): Action
    {
        return $action->label('Delete for good')->icon('heroicon-m-trash')->color('danger')
            ->visible(fn () => auth()->user()?->can('deleteAny', Ticket::class))
            ->modalHeading('Delete for good?')
            ->modalDescription('The ticket, with its messages, files and history, is removed for good. This cannot be undone. Real tickets should be closed instead; this is for clearing out tests.')
            ->modalSubmitActionLabel('Delete')
            ->schema([
                TextInput::make('password')->label('Your password')->password()->revealable()->required()->currentPassword()
                    ->validationMessages(['current_password' => 'That is not your password.']),
            ]);
    }

    public static function resolutionField(): Textarea
    {
        return Textarea::make('resolution')->label('What was wrong, and how was it fixed?')->rows(3)->maxLength(5000)
            ->helperText('Only we see this. It shows in the device\'s history next time.')
            ->aiGuide('A note for our own technicians who meet this problem again: first the cause, then what fixed it, then anything to watch for. One to four sentences. Technical terms are fine.');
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
