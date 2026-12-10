<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\AssetResource\Pages;
use App\Jobs\SyncLibreNmsDevices;
use App\Livewire\AiHelp;
use App\Livewire\DeviceMonitor;
use App\Livewire\HistoryLog;
use App\Models\Asset;
use App\Models\MonitorAlert;
use App\Models\Site;
use App\Services\Ai\Assistant;
use App\Services\Reports\MonthlyReports;
use App\Services\Support\History;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class AssetResource extends Resource
{
    protected static ?string $model = Asset::class;

    protected static ?string $modelLabel = 'device';

    protected static ?string $slug = 'devices';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-server-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'Companies';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'hostname', 'sys_name', 'description', 'ip'];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('telco');
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ['Company' => $record->telco->name];
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255)->disabled(fn (?Asset $record) => $record?->librenms_device_id !== null),
            TextInput::make('ip')->label('IP address')->ip()->disabled(fn (?Asset $record) => $record?->librenms_device_id !== null),
            Select::make('site_id')->label('Location')->placeholder('None')
                ->options(fn (?Asset $record) => $record ? Site::where('telco_id', $record->telco_id)->orderBy('name')->pluck('name', 'id') : [])
                ->disabled(fn (?Asset $record) => $record?->librenms_device_id !== null)
                ->helperText(fn (?Asset $record) => $record?->librenms_device_id !== null ? 'From LibreNMS.' : 'Add places under the company\'s Locations tab.'),
            Select::make('in_scope')->label('Do we support this device?')->placeholder('Decide by type')->options([1 => 'Yes', 0 => 'No'])
                ->helperText('By default, MikroTik and servers are supported. Only supported devices open tickets automatically.'),
            Textarea::make('notes')->rows(3)->columnSpanFull()
                ->aiGuide('Our notes on this device: what it does, how to reach it and anything unusual about it. Short lines. Never passwords.'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $cached = null;
        $summary = function (Asset $record) use (&$cached): array {
            return $cached ??= app(History::class)->deviceSummary($record);
        };

        return $schema->columns(1)->components([
            Section::make('Device')->columns(['default' => 2, 'md' => 4])->schema([
                TextEntry::make('telco.name')->label('Company')->url(fn (Asset $record) => TelcoResource::getUrl('view', ['record' => $record->telco_id])),
                TextEntry::make('state')->label('Status')->badge()->state(fn (Asset $record) => self::state($record)[0])->color(fn (Asset $record) => self::state($record)[1]),
                TextEntry::make('ip')->label('IP address')->placeholder('Not set')->copyable(),
                TextEntry::make('hostname')->copyable()->visible(fn (Asset $record) => filled($record->hostname) && $record->hostname !== $record->ip),
                TextEntry::make('sys_name')->label('System name')->copyable()->visible(fn (Asset $record) => filled($record->sys_name)),
                TextEntry::make('description')->label('Description in LibreNMS')->visible(fn (Asset $record) => filled($record->description)),
                TextEntry::make('site.name')->label('Site')->placeholder('Not set'),
                TextEntry::make('os')->label('Type')->placeholder('Not set'),
                TextEntry::make('hardware')->placeholder('Not set'),
                TextEntry::make('version')->placeholder('Not set'),
                TextEntry::make('supported')->label('Do we support it?')->state(fn (Asset $record) => $record->isInScope() ? 'Yes' : 'No'),
                TextEntry::make('notes')->columnSpanFull()->visible(fn ($state) => filled($state))->formatStateUsing(fn (string $state) => new HtmlString(nl2br(e($state)))),
            ]),
            Section::make('Is there a problem?')->visible(fn (Asset $record) => Assistant::enabled() && $record->archived_at === null)->schema([Livewire::make(AiHelp::class)->key('ai')]),
            Livewire::make(DeviceMonitor::class)->key('monitor')->visible(fn (Asset $record) => $record->hasLiveMonitoring()),
            Section::make('Last 12 months')->columns(['default' => 2, 'md' => 5])->schema([
                TextEntry::make('tickets_total')->label('Tickets')->state(fn (Asset $record) => $summary($record)['tickets']),
                TextEntry::make('alerts_total')->label('Alerts')->state(fn (Asset $record) => $summary($record)['alerts']),
                TextEntry::make('critical')->label('Time in critical alerts')->state(fn (Asset $record) => ($minutes = $summary($record)['minutes']) ? MonthlyReports::duration($minutes) : 'None'),
                TextEntry::make('common')->label('Most common problem')->placeholder('None')->state(fn (Asset $record) => $summary($record)['common']),
                TextEntry::make('last')->label('Last problem')->placeholder('None')->state(fn (Asset $record) => $summary($record)['last'])->since()->dateTimeTooltip(),
            ]),
            Section::make('History')
                ->headerActions([self::librenmsAction('alerts')->label('All alerts in LibreNMS')])
                ->schema([Livewire::make(HistoryLog::class)->key('history')]),
        ]);
    }

    /** @return array{string, string} */
    private static function state(Asset $asset): array
    {
        return match (true) {
            $asset->archived_at !== null => ['Removed', 'gray'],
            $asset->is_up === null => ['Unknown', 'gray'],
            $asset->is_up => ['Up', 'success'],
            default => ['Down', 'danger'],
        };
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['telco', 'site', 'connection'])->whereHas('telco', fn (Builder $q) => $q->where('is_active', true)))
            ->defaultSort('name')
            ->emptyStateHeading('No devices')->emptyStateDescription('Connect a company to LibreNMS and they are added automatically.')
            ->columns([
                TextColumn::make('name')->searchable(['name', 'hostname', 'sys_name', 'description', 'ip'])->sortable()->description(fn (Asset $record) => collect([$record->telco->code, $record->description, $record->ip])->filter()->implode(' · ')),
                TextColumn::make('os')->label('Type')->visibleFrom('md'),
                TextColumn::make('site.name')->visibleFrom('lg'),
                TextColumn::make('recent_tickets_count')->label('Tickets, 12 months')->sortable()->visibleFrom('sm')
                    ->counts(['tickets as recent_tickets_count' => fn (Builder $q) => $q->whereNull('merged_into_id')->where('created_at', '>=', now()->subYear())]),
                TextColumn::make('recent_alerts_count')->label('Alerts, 12 months')->sortable()->visibleFrom('md')
                    ->counts(['alerts as recent_alerts_count' => fn (Builder $q) => $q->where('raised_at', '>=', now()->subYear())]),
                IconColumn::make('is_up')->label('Up')->boolean()->placeholder('Unknown')->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('telco_id')->label('Company')->relationship('telco', 'name')->searchable()->preload(),
                TernaryFilter::make('archived')->label('Devices')->placeholder('All')->trueLabel('Removed')->falseLabel('In use')->default(false)
                    ->queries(true: fn (Builder $q) => $q->whereNotNull('archived_at'), false: fn (Builder $q) => $q->whereNull('archived_at')),
            ])
            ->recordActions([self::librenmsAction()]);
    }

    /** Opens the device in the company's own LibreNMS. */
    public static function librenmsAction(string $tab = ''): Action
    {
        return Action::make('librenms')->label('LibreNMS')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
            ->visible(fn (Asset|MonitorAlert $record) => $record->librenmsUrl() !== null)
            ->url(fn (Asset|MonitorAlert $record) => $record->librenmsUrl($tab), shouldOpenInNewTab: true);
    }

    /** @param  \Closure(): Builder  $connections  Which LibreNMS servers to ask. */
    public static function syncAction(\Closure $connections): Action
    {
        return Action::make('sync')->label('Get devices now')->icon('heroicon-m-arrow-path')->color('gray')
            ->visible(fn () => $connections()->monitored()->exists())
            ->action(function () use ($connections): void {
                $connections()->monitored()->pluck('id')->each(fn (int $id) => SyncLibreNmsDevices::dispatch($id));
                Notification::make()->success()->title('Getting devices from LibreNMS')->body('Refresh this page in a minute.')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAssets::route('/'),
            'view' => Pages\ViewAsset::route('/{record}'),
        ];
    }
}
