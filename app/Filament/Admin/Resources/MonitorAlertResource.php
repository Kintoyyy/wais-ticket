<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\MonitorAlertResource\Pages;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\AlertsRelationManager;
use App\Models\MonitorAlert;
use App\Services\LibreNms\AlertTicketService;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class MonitorAlertResource extends Resource
{
    protected static ?string $model = MonitorAlert::class;

    protected static ?string $modelLabel = 'alert';

    protected static ?string $slug = 'alerts';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bell-alert';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 2;

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['telco', 'asset', 'ticket', 'connection'])->whereHas('telco', fn ($q) => $q->where('is_active', true)))
            ->defaultSort('raised_at', 'desc')->poll('30s')
            ->emptyStateHeading('No alerts')->emptyStateDescription('LibreNMS alerts from every connected company appear here.')
            ->columns([
                TextColumn::make('severity')->badge()->color(fn (string $state) => match ($state) {
                    'critical' => 'danger', 'warning' => 'warning', default => 'gray'
                }),
                TextColumn::make('telco.code')->label('Company')->badge()->color('gray')->hiddenOn(AlertsRelationManager::class),
                TextColumn::make('asset.name')->label('Device')->placeholder(fn (MonitorAlert $record) => "Device {$record->device_id}")->searchable()
                    ->url(fn (MonitorAlert $record) => $record->asset_id ? AssetResource::getUrl('view', ['record' => $record->asset_id]) : null),
                TextColumn::make('rule_name')->label('Alert')->wrap()->searchable(),
                TextColumn::make('raised_at')->label('Since')->since()->dateTimeTooltip()->sortable(),
                TextColumn::make('cleared_at')->label('Recovered')->since()->placeholder('Still open'),
                TextColumn::make('ticket.number')->label('Ticket')->placeholder('None')
                    ->url(fn (MonitorAlert $record) => $record->ticket_id ? TicketResource::getUrl('view', ['record' => $record->ticket_id]) : null),
            ])
            ->filters([
                TernaryFilter::make('open')->label('Status')->placeholder('All')->trueLabel('Still open')->falseLabel('Recovered')->default(true)
                    ->queries(true: fn ($q) => $q->whereNotNull('open_key'), false: fn ($q) => $q->whereNull('open_key')),
                SelectFilter::make('telco_id')->label('Company')->relationship('telco', 'name')->hidden(fn ($livewire) => $livewire instanceof AlertsRelationManager),
                SelectFilter::make('severity')->options(['critical' => 'Critical', 'warning' => 'Warning', 'ok' => 'OK']),
            ])
            ->recordActions([
                AssetResource::librenmsAction(),
                Action::make('ticket')->label('Create ticket')->icon('heroicon-m-plus')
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
