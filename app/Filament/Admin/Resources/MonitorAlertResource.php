<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Severity;
use App\Filament\Admin\Resources\MonitorAlertResource\Pages;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\AlertsRelationManager;
use App\Filament\Support\PickTicket;
use App\Models\MonitorAlert;
use App\Models\Ticket;
use App\Services\LibreNms\AlertTicketService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Component;

class MonitorAlertResource extends Resource
{
    protected static ?string $model = MonitorAlert::class;

    protected static ?string $modelLabel = 'alert';

    protected static ?string $slug = 'alerts';

    protected static ?string $navigationLabel = 'Alerts and faults';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 2;

    public static function table(Table $table): Table
    {
        $isDismissed = fn (Component $livewire): bool => ($livewire->getTableFilterState('status')['value'] ?? null) === 'dismissed';

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['telco', 'asset', 'ticket', 'connection', 'dismissedBy'])->whereHas('telco', fn ($q) => $q->where('is_active', true)))
            ->defaultSort('raised_at', 'desc')->poll('30s')
            ->emptyStateHeading('No alerts')->emptyStateDescription('LibreNMS alerts and faults from every connected company appear here.')
            ->columns([
                TextColumn::make('severity')->badge()->formatStateUsing(fn (string $state) => ucfirst($state))->color(fn (string $state) => match ($state) {
                    'critical' => 'danger', 'warning' => 'warning', default => 'gray'
                }),
                TextColumn::make('telco.code')->label('Company')->badge()->color('gray')->hiddenOn(AlertsRelationManager::class),
                TextColumn::make('asset.name')->label('Device')->placeholder(fn (MonitorAlert $record) => "Device {$record->device_id}")->searchable()
                    ->url(fn (MonitorAlert $record) => $record->asset_id ? AssetResource::getUrl('view', ['record' => $record->asset_id]) : null),
                TextColumn::make('rule_name')->label('Problem')->wrap()->searchable(['rule_name', 'fault'])->extraCellAttributes(['style' => 'min-width:16rem'])
                    ->description(fn (MonitorAlert $record) => $record->fault),
                TextColumn::make('handled')->label('Status')->badge()->color('gray')->state(fn (MonitorAlert $record) => match (true) {
                    $record->dismissed_at !== null => 'Dismissed by '.($record->dismissedBy?->name ?? 'someone'),
                    $record->cleared_at !== null => 'Recovered '.$record->cleared_at->diffForHumans(),
                    $record->is_acknowledged => 'Acknowledged',
                    default => null,
                })->placeholder('New'),
                TextColumn::make('raised_at')->label('Since')->since()->dateTimeTooltip()->sortable(),
                TextColumn::make('ticket.number')->label('Ticket')->placeholder('None')
                    ->url(fn (MonitorAlert $record) => $record->ticket_id ? TicketResource::getUrl('view', ['record' => $record->ticket_id]) : null),
            ])
            ->filters([
                SelectFilter::make('status')->placeholder('All')->default('open')->options(['open' => 'Still open', 'dismissed' => 'Dismissed', 'recovered' => 'Recovered'])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'open' => $query->unhandled(),
                        'dismissed' => $query->whereNotNull('open_key')->whereNotNull('dismissed_at'),
                        'recovered' => $query->whereNull('open_key'),
                        default => $query,
                    }),
                SelectFilter::make('telco_id')->label('Company')->relationship('telco', 'name')->hidden(fn ($livewire) => $livewire instanceof AlertsRelationManager),
                SelectFilter::make('severity')->options(['critical' => 'Critical', 'warning' => 'Warning', 'ok' => 'OK']),
            ])
            ->groups([
                Group::make('asset.name')->label('Device')->collapsible(),
                Group::make('rule_name')->label('Problem')->collapsible(),
                Group::make('telco.name')->label('Company')->collapsible(),
            ])
            ->toolbarActions([
                BulkAction::make('ticket')->label('Create a ticket')->icon('heroicon-m-ticket')->deselectRecordsAfterCompletion()
                    ->modalDescription('One ticket for each company. Any that are already on a ticket stay there.')->modalSubmitActionLabel('Create')
                    ->schema([
                        TextInput::make('subject')->maxLength(255)->placeholder('Leave blank and we\'ll write one'),
                        Select::make('severity')->options(Severity::class)->required(),
                    ])
                    ->fillForm(fn (Collection $records) => ['severity' => $records->contains('severity', 'critical') ? Severity::S2 : Severity::S3])
                    ->action(function (Collection $records, array $data, Component $livewire): void {
                        $tickets = app(AlertTicketService::class)->createFromAlerts($records, auth()->user(), $data);

                        if ($tickets->count() === 1) {
                            $livewire->redirect(TicketResource::getUrl('view', ['record' => $tickets->first()]));
                        } elseif ($tickets->isEmpty()) {
                            Notification::make()->warning()->title('They are all on tickets already')->send();
                        } else {
                            Notification::make()->success()->title("Created {$tickets->count()} tickets")->body($tickets->pluck('number')->implode(', '))->send();
                        }
                    }),
                BulkAction::make('existing')->label('Add to a ticket')->icon('heroicon-m-link')->color('gray')->deselectRecordsAfterCompletion()
                    ->schema([PickTicket::field()])
                    ->action(function (Collection $records, array $data): void {
                        $ticket = Ticket::findOrFail($data['ticket_id']);
                        $added = app(AlertTicketService::class)->addToTicket($records, $ticket);
                        $left = $records->count() - $added;
                        Notification::make()->status($added ? 'success' : 'warning')->title("Added {$added} to {$ticket->number}")
                            ->body($left ? "{$left} left out, because they are on another ticket or from another company." : null)->send();
                    }),
                BulkAction::make('dismiss')->icon('heroicon-m-eye-slash')->color('gray')->requiresConfirmation()->deselectRecordsAfterCompletion()
                    ->modalHeading('Dismiss these?')->modalDescription('They are hidden, and open no ticket, until they recover and happen again. Nothing changes in LibreNMS.')->modalSubmitActionLabel('Dismiss')
                    ->hidden(fn (Component $livewire) => $isDismissed($livewire))
                    ->action(function (Collection $records): void {
                        app(AlertTicketService::class)->dismiss($records, auth()->user());
                        Notification::make()->success()->title("Dismissed {$records->count()}")->send();
                    }),
                BulkAction::make('bringBack')->label('Bring back')->icon('heroicon-m-arrow-uturn-left')->color('gray')->deselectRecordsAfterCompletion()
                    ->visible(fn (Component $livewire) => $isDismissed($livewire))
                    ->action(fn (Collection $records) => app(AlertTicketService::class)->bringBack($records)),
            ])
            ->recordActions([
                AssetResource::librenmsAction()->iconButton()->tooltip('Open in LibreNMS'),
                Action::make('ticket')->label('Create ticket')->icon('heroicon-m-ticket')->iconButton()->tooltip('Create a ticket')
                    ->visible(fn (MonitorAlert $record) => $record->ticket_id === null)
                    ->action(function (MonitorAlert $record, $livewire): void {
                        $ticket = app(AlertTicketService::class)->createFromAlert($record, auth()->user());
                        $livewire->redirect(TicketResource::getUrl('view', ['record' => $ticket]));
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListMonitorAlerts::route('/')];
    }
}
