<?php

namespace App\Filament\Admin\Resources;

use App\Enums\Role;
use App\Enums\Severity;
use App\Filament\Admin\Resources\TelcoResource\Pages;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers as RM;
use App\Livewire\AiHelp;
use App\Livewire\ProxmoxOverview;
use App\Models\AiNote;
use App\Models\CloudflareTunnel;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\ToolConnection;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\Assistant;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class TelcoResource extends Resource
{
    protected static ?string $model = Telco::class;

    protected static ?string $modelLabel = 'company';

    protected static ?string $pluralModelLabel = 'companies';

    protected static ?string $slug = 'companies';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static string|\UnitEnum|null $navigationGroup = 'Companies';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Company')->columns(2)->schema([
                TextInput::make('name')->required()->maxLength(255),
                TextInput::make('code')->label('Short code')->required()->alphaDash()->maxLength(12)->unique(ignoreRecord: true),
                Select::make('account_manager_id')->label('Account manager')->searchable()
                    ->options(fn () => User::whereNull('telco_id')->whereIn('role', Role::staff())->orderBy('name')->pluck('name', 'id')),
                Select::make('default_assignee_id')->label('Assign their new tickets to')->searchable()->placeholder('Nobody, until someone takes it')
                    ->options(fn () => User::whereNull('telco_id')->whereIn('role', Role::staff())->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                    ->helperText('Only while they are marked available. Otherwise, or with nobody chosen, the issue type\'s rules in Settings decide, and if there are none it stays unassigned.'),
                FileUpload::make('logo_path')->label('Company logo')->disk('public')->directory('company-logos')->visibility('public')
                    // No SVG: it can carry scripts.
                    ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(1024)
                    ->automaticallyResizeImagesMode('contain')->automaticallyResizeImagesToWidth('600')->automaticallyResizeImagesToHeight('600')->imageResizeUpscale(false)
                    ->helperText('PNG, JPG or WebP. Their staff see it in the portal.'),
            ]),
            Section::make('Billing')->columns(2)->collapsible()->visible(fn () => auth()->user()->can('create', Transaction::class))->schema([
                Toggle::make('show_billing')->label('Show billing to their managers')->live()->columnSpanFull()
                    ->helperText('Their managers see what they owe and where to pay in the portal, and can send proof of payment. Off, billing stays with our admins.'),
                Toggle::make('email_bills')->label('Email them their bills')->default(true)->live()->visible(fn (Get $get) => (bool) $get('show_billing'))
                    ->helperText(fn () => config('support.billing.company_emails') ? 'Before each is due, and weekly once late, with the PDF.' : 'Bill emails are turned off for everyone under Settings, Billing.'),
                TextInput::make('bill_days_before')->label('Send each bill this long before it is due')->integer()->minValue(0)->maxValue(60)->suffix('days')
                    ->placeholder(fn () => (string) config('support.billing.days_before'))->helperText('Empty uses the number in Settings.')
                    ->visible(fn (Get $get) => $get('show_billing') && $get('email_bills')),
                TextInput::make('billing_email')->label('Billing email')->email()->maxLength(255)->placeholder('accounting@company.ph')
                    ->helperText('Bills go here as well as to their managers.')->visible(fn (Get $get) => (bool) $get('show_billing')),
                Textarea::make('billing_address')->label('Billing address')->rows(2)->maxLength(500)->helperText('Under "Bill to" on bills and receipts.'),
                TextInput::make('tin')->label('TIN')->maxLength(30)->placeholder('000-000-000-00000'),
                Textarea::make('billing_instructions')->label('Payment instructions for them')->rows(3)->maxLength(2000)->columnSpanFull()
                    ->placeholder('Pay to our BPI account only. Use your company code as the reference.')
                    ->helperText('Printed on their bills and Billing page, above the ways to pay.')->visible(fn (Get $get) => (bool) $get('show_billing')),
            ]),
            Section::make('Network')->columns(2)->schema([
                TextInput::make('asn')->label('ASN')->maxLength(20),
                TextInput::make('technology')->placeholder('FTTH, wireless')->maxLength(255),
                TextInput::make('subscriber_count')->numeric()->minValue(0),
                Textarea::make('coverage_areas')->rows(2)->maxLength(2000)
                    ->aiGuide('The towns, cities or provinces this company serves, as one comma-separated list with correct place names.'),
                Repeater::make('upstreams')->label('Upstream providers')->columns(2)->columnSpanFull()->defaultItems(0)
                    ->collapsible()->itemLabel(fn (array $state): ?string => $state['name'] ?? null)->addActionLabel('Add an upstream provider')
                    ->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        TextInput::make('circuit')->label('Circuit ID or capacity')->placeholder('CID 12345 · 1 Gbps')->maxLength(255),
                        TextInput::make('hotline')->label('NOC hotline')->tel()->maxLength(60),
                        TextInput::make('noc_email')->label('NOC email')->email()->maxLength(255),
                        TextInput::make('account_manager')->label('Their account manager')->maxLength(255),
                        TextInput::make('account_manager_phone')->label('Account manager\'s number')->tel()->maxLength(60),
                        TextInput::make('account_manager_email')->label('Account manager\'s email')->email()->maxLength(255),
                        Textarea::make('notes')->label('Notes')->rows(2)->maxLength(2000)->placeholder('When to call the account manager instead of the NOC, escalation numbers, and so on.')->columnSpanFull(),
                    ]),
            ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        $active = fn (Telco $record) => Ticket::active()->where('telco_id', $record->id);

        return $schema->columns(['default' => 1, 'lg' => 3])->components([
            View::make('filament.warnings')->columnSpanFull()
                ->visible(fn (Telco $record) => $record->notes()->warnings()->exists() || $record->maintenanceWindows()->where('starts_at', '<=', now())->where('ends_at', '>=', now())->exists()),
            Group::make([
                Section::make('Right now')->columns(['default' => 2, 'md' => 5])->schema([
                    TextEntry::make('open')->label('Open tickets')->state(fn (Telco $record) => $active($record)->count()),
                    TextEntry::make('urgent')->label('Urgent')->state(fn (Telco $record) => $active($record)->whereIn('severity', [Severity::S1, Severity::S2])->count()),
                    TextEntry::make('alerts')->label('Open alerts')->state(fn (Telco $record) => $record->monitorAlerts()->unhandled()->count()),
                    TextEntry::make('monitoring')->label('LibreNMS')->badge()
                        ->state(fn (Telco $record) => self::monitoring($record)[0])->color(fn (Telco $record) => self::monitoring($record)[1])
                        ->tooltip(fn (Telco $record) => $record->librenmsConnection?->last_error),
                    TextEntry::make('cloudflared')->label('Cloudflared')->badge()
                        ->state(fn (Telco $record) => self::cloudflared($record)['label'])
                        ->color(fn (Telco $record) => self::cloudflared($record)['color'])
                        ->tooltip(fn (Telco $record) => self::cloudflared($record)['tooltip'])
                        ->url(fn (Telco $record) => self::cloudflared($record)['url'], shouldOpenInNewTab: true)
                        ->icon(fn (Telco $record) => self::cloudflared($record)['url'] ? 'heroicon-m-arrow-top-right-on-square' : null)->iconPosition('after'),
                    TextEntry::make('repeat')->label('Most reported devices, last 30 days')->columnSpanFull()->placeholder('None')
                        ->state(fn (Telco $record) => Ticket::where('telco_id', $record->id)->where('created_at', '>=', now()->subDays(30))->whereNotNull('asset_id')
                            ->selectRaw('asset_id, count(*) as total')->groupBy('asset_id')->havingRaw('count(*) > 1')->orderByDesc('total')->limit(3)->with('asset')->get()
                            ->map(fn (Ticket $t) => "{$t->asset?->name} ({$t->total})")->all())->badge()->color('gray'),
                ]),
                Section::make('Virtual machines and containers')->icon('heroicon-o-server-stack')->collapsible()->persistCollapsed()->id('vms')
                    ->description('From Proxmox. Click a name to see its tasks.')
                    ->visible(fn (Telco $record) => $record->toolConnections()->where(['kind' => ToolConnection::PROXMOX, 'is_enabled' => true])->exists())
                    ->schema([Livewire::make(ProxmoxOverview::class)->key('proxmox')->lazy()]),
                Section::make('Server locations')->icon('heroicon-o-map-pin')->collapsible()->persistCollapsed()->id('map')
                    ->description('Click a pin for its devices. Add or move places under Locations.')
                    ->visible(fn (Telco $record) => $record->sites()->whereNotNull('lat')->whereNotNull('lng')->exists())
                    ->schema([View::make('filament.server-map')]),
                // Long, so it starts closed below the rest. It remembers whether you opened it.
                Section::make('Do any devices have a problem?')->icon('heroicon-o-sparkles')->collapsible()->collapsed()->persistCollapsed()->id('device-check')
                    ->description(fn (Telco $record) => self::deviceCheckSummary($record))
                    ->visible(fn (Telco $record) => Assistant::enabled() && $record->is_active && $record->assets()->whereNull('archived_at')->exists())
                    ->schema([Livewire::make(AiHelp::class)->key('ai')]),
            ])->columnSpan(['lg' => 2]),
            // Short facts sit beside the summary, so the page stays short.
            Group::make([
                Section::make('Who to call')->schema([View::make('filament.contacts')]),
                Section::make('Network')->columns(2)->schema([
                    TextEntry::make('asn')->label('ASN')->placeholder('Not set'),
                    TextEntry::make('technology')->placeholder('Not set'),
                    TextEntry::make('subscriber_count')->label('Subscribers')->numeric()->placeholder('Not set'),
                    TextEntry::make('accountManager.name')->label('Account manager')->placeholder('Not set'),
                    TextEntry::make('coverage_areas')->placeholder('Not set'),
                    View::make('filament.upstreams')->columnSpanFull(),
                ]),
            ])->columnSpan(['lg' => 1]),
        ]);
    }

    /** What the AI found last time, so the closed box still says whether it is worth opening. */
    private static function deviceCheckSummary(Telco $telco): string
    {
        $answer = AiNote::lastAnswerFor($telco);

        if (! $answer) {
            return 'Not checked yet. Open to ask the AI.';
        }

        $found = collect($answer->result['devices'] ?? []);
        $problems = $found->where('status', 'problem')->count();
        $watch = $found->where('status', 'watch')->count();

        return implode(' ', array_filter([
            $problems ? str('device')->plural($problems, prependCount: true).' with a problem.' : null,
            $watch ? "{$watch} to keep an eye on." : null,
            $problems + $watch === 0 ? 'Nothing found.' : null,
            'Checked '.$answer->created_at->diffForHumans().'.',
        ]));
    }

    /** @return array{string, string} */
    private static function monitoring(Telco $telco): array
    {
        $c = $telco->librenmsConnection;

        return match (true) {
            ! $c => ['Not connected', 'gray'],
            ! $c->is_enabled => ['Off', 'gray'],
            $c->failing_since !== null => ['Not reachable', 'danger'],
            $c->last_success_at !== null => ['Connected', 'success'],
            default => ['Waiting for first check', 'warning'],
        };
    }

    /** @return array{label: string, color: string, tooltip: ?string, url: ?string} */
    private static function cloudflared(Telco $record): array
    {
        $tunnels = $record->cloudflareTunnels()->orderBy('name')->get();

        if ($tunnels->isEmpty()) {
            return ['label' => 'Not linked', 'color' => 'gray', 'tooltip' => null, 'url' => null];
        }

        $down = $tunnels->where('status', 'down');
        $degraded = $tunnels->where('status', 'degraded');
        $healthy = $tunnels->where('status', 'healthy');
        $total = $tunnels->count();
        $first = $down->first() ?? $degraded->first() ?? $tunnels->first();

        [$label, $color] = match (true) {
            $down->isNotEmpty() => [$total === 1 ? 'Down' : "{$down->count()} of {$total} down", 'danger'],
            $degraded->isNotEmpty() => [$total === 1 ? 'Partly up' : "{$degraded->count()} of {$total} partly up", 'warning'],
            $healthy->count() === $total => [$total === 1 ? 'Up' : "{$total} up", 'success'],
            default => [$first->statusLabel(), $first->statusColor()],
        };

        $tooltip = $tunnels->map(fn (CloudflareTunnel $t): string => "{$t->name}: {$t->statusLabel()}".($t->connectors ? " ({$t->connectors} ".str('connection')->plural($t->connectors).')' : ''))->implode("\n");

        return ['label' => $label, 'color' => $color, 'tooltip' => $tooltip, 'url' => $first->dashboardUrl()];
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('name')->columns([
            ImageColumn::make('logo_path')->label('')->disk('public')->visibility('public')->imageHeight(32)->extraImgAttributes(['style' => 'object-fit:contain']),
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('code')->badge()->color('gray')->searchable(),
            TextColumn::make('open_count')->label('Open tickets')->counts(['tickets as open_count' => fn (Builder $q) => $q->active()])->sortable(),
            TextColumn::make('accountManager.name')->label('Account manager')->placeholder('Not set'),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            RM\NotesRelationManager::class, RM\ContactsRelationManager::class, RM\ContractsRelationManager::class,
            RM\MaintenanceWindowsRelationManager::class, RM\AssetsRelationManager::class, RM\DomainsRelationManager::class, RM\SitesRelationManager::class, RM\AlertsRelationManager::class, RM\TicketsRelationManager::class,
            RM\HistoryRelationManager::class,
            'payments' => RelationGroup::make('Billing', [
                RM\TransactionsRelationManager::class, RM\ProjectsRelationManager::class, RM\RetainersRelationManager::class, RM\PaymentSubmissionsRelationManager::class,
            ])->icon('heroicon-o-banknotes'),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTelcos::route('/'),
            'create' => Pages\CreateTelco::route('/create'),
            'view' => Pages\ViewTelco::route('/{record}'),
            'edit' => Pages\EditTelco::route('/{record}/edit'),
        ];
    }
}
