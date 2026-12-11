<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Pages\Settings\CloudflareSettings;
use App\Models\CloudflareHostname;
use App\Models\CloudflareTunnel;
use App\Models\CloudflareZone;
use App\Models\Telco;
use App\Services\Cloudflare\CloudflareClient;
use App\Services\Cloudflare\CloudflareSync;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Says whose each cloudflared tunnel is. Its subdomains then show on that company's Domains tab. */
class Tunnels extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $cluster = SettingsCluster::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'tunnels';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function getSubheading(): string
    {
        $sync = Cache::get('cloudflare.sync');

        return 'Pick whose each tunnel is. Its subdomains then show on that company\'s Domains tab. '.match (true) {
            ! CloudflareClient::enabled() => 'Add a Cloudflare token first.',
            ! $sync => 'Not synced yet.',
            (bool) $sync['error'] => 'The last sync failed: '.$sync['error'],
            default => 'Synced '.Carbon::parse($sync['at'])->diffForHumans().'. '.implode(' ', $sync['warnings']),
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('suggest')->label('Link by name')->icon('heroicon-m-sparkles')->color('gray')
                ->visible(fn () => $this->suggestions()->isNotEmpty())
                ->requiresConfirmation()->modalHeading('Link these tunnels?')
                ->modalDescription(fn () => $this->suggestions()->map(fn (Telco $telco, string $tunnel) => "{$tunnel} → {$telco->name}")->implode(', ').'. Each matched a company\'s code or name.')
                ->modalSubmitActionLabel('Link them')
                ->action(function (): void {
                    foreach ($this->suggestions() as $name => $telco) {
                        CloudflareTunnel::where('name', $name)->whereNull('telco_id')->update(['telco_id' => $telco->id]);
                    }
                    CloudflareHostname::refreshCompanies();
                    Notification::make()->success()->title('Linked')->send();
                }),
            $this->domainsAction(),
            Action::make('sync')->label('Sync now')->icon('heroicon-m-arrow-path')->color('gray')
                ->visible(fn () => CloudflareClient::enabled())
                ->action(function (CloudflareSync $sync): void {
                    $result = $sync->run();
                    $result['error']
                        ? Notification::make()->danger()->title('Could not sync')->body($result['error'])->send()
                        : Notification::make()->success()->title("{$result['tunnels']} tunnels, {$result['hostnames']} subdomains")->body(implode(' ', $result['warnings']) ?: null)->send();
                }),
            Action::make('setUp')->label('Set up Cloudflare')->url(CloudflareSettings::getUrl())->visible(fn () => ! CloudflareClient::enabled()),
        ];
    }

    /** For subdomains that point straight at a server, not through a tunnel: they follow their domain's company. */
    private function domainsAction(): Action
    {
        return Action::make('domains')->label('Domains not through a tunnel')->color('gray')
            ->visible(fn () => CloudflareHostname::whereNull('cloudflare_tunnel_id')->exists())
            ->modalHeading('Whose is each domain?')
            ->modalDescription('Only for subdomains that point straight at a server instead of through a tunnel. Those show on their domain\'s company.')
            ->modalSubmitActionLabel('Save')->modalWidth('2xl')
            ->fillForm(fn () => ['zones' => CloudflareZone::pluck('telco_id', 'id')->all()])
            ->schema(fn () => CloudflareZone::whereHas('hostnames', fn ($q) => $q->whereNull('cloudflare_tunnel_id'))
                ->withCount(['hostnames' => fn ($q) => $q->whereNull('cloudflare_tunnel_id')])->orderBy('name')->get()
                ->map(fn (CloudflareZone $zone) => Select::make("zones.{$zone->id}")->label($zone->name)->options(fn () => self::companies())->searchable()->placeholder('Not linked')
                    ->helperText($zone->hostnames_count.' '.Str::plural('subdomain', $zone->hostnames_count).' not through a tunnel'))->all())
            ->action(function (array $data): void {
                foreach ($data['zones'] ?? [] as $id => $telcoId) {
                    CloudflareZone::whereKey($id)->update(['telco_id' => $telcoId ?: null]);
                }
                CloudflareHostname::refreshCompanies();
                Notification::make()->success()->title('Saved')->send();
            });
    }

    /** @return array<int, string> */
    private static function companies(): array
    {
        return Telco::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    /**
     * Unlinked tunnels whose name fits just one company.
     *
     * @return Collection<string, Telco>
     */
    public function suggestions(): Collection
    {
        $telcos = Telco::where('is_active', true)->get();

        return CloudflareTunnel::whereNull('telco_id')->orderBy('name')->get()
            ->mapWithKeys(fn (CloudflareTunnel $t) => [$t->name => $telcos->firstWhere('id', self::suggest($t->name, $telcos))])->filter();
    }

    /** The company whose code or first name a tunnel or domain is named after, if just one fits. */
    public static function suggest(string $name, Collection $telcos): ?int
    {
        $words = collect(preg_split('/[^a-z0-9]+/', strtolower($name)))->filter(fn (string $w) => strlen($w) >= 3);
        $fits = $telcos->filter(fn (Telco $t) => collect([strtolower((string) $t->code), Str::before(strtolower($t->name), ' ')])
            ->filter(fn (string $key) => strlen($key) >= 3)->contains(fn (string $key) => $words->contains($key) || str_contains(strtolower($name), $key)));

        return $fits->count() === 1 ? $fits->first()->id : null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(CloudflareTunnel::query()->withCount('hostnames'))
            ->defaultSort('name')
            ->paginated(false)
            ->emptyStateHeading('No tunnels yet')->emptyStateDescription('Set up Cloudflare and sync, and its tunnels appear here.')
            ->columns([
                TextColumn::make('name')->label('Tunnel')->weight('medium')->searchable()->sortable()
                    ->url(fn (CloudflareTunnel $record) => $record->dashboardUrl(), shouldOpenInNewTab: true)
                    ->color(fn (CloudflareTunnel $record) => $record->dashboardUrl() ? 'primary' : null)
                    ->icon(fn (CloudflareTunnel $record) => $record->dashboardUrl() ? 'heroicon-m-arrow-top-right-on-square' : null)->iconPosition('after'),
                TextColumn::make('status')->badge()->formatStateUsing(fn (CloudflareTunnel $record) => $record->statusLabel())->color(fn (CloudflareTunnel $record) => $record->statusColor())
                    ->tooltip(fn (CloudflareTunnel $record) => $record->connectors ? "{$record->connectors} ".str('connection')->plural($record->connectors) : null),
                TextColumn::make('hostnames_count')->label('Subdomains')->sortable(),
                SelectColumn::make('telco_id')->label('Company')->options(fn () => self::companies())->placeholder('Not linked')->searchableOptions()
                    ->afterStateUpdated(fn () => CloudflareHostname::refreshCompanies()),
            ]);
    }
}
