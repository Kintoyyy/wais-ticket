<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Pages\Settings\CloudflareSettings;
use App\Filament\Support\DomainTable;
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
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Every subdomain in our Cloudflare account, the tunnel it goes through and whose it is. */
class Domains extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string|\UnitEnum|null $navigationGroup = 'Companies';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'domains';

    public static function canAccess(): bool
    {
        return auth()->user()?->isStaff() ?? false;
    }

    public function getSubheading(): string
    {
        $sync = Cache::get('cloudflare.sync');

        return match (true) {
            ! CloudflareClient::enabled() => 'Add a Cloudflare token in Settings to list every company\'s subdomains and tunnels.',
            ! $sync => 'Not synced yet.',
            (bool) $sync['error'] => 'The last sync failed: '.$sync['error'],
            default => 'From Cloudflare, '.Carbon::parse($sync['at'])->diffForHumans().'. Click a subdomain to open it. '.implode(' ', $sync['warnings']),
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->linkAction(),
            Action::make('sync')->label('Sync now')->icon('heroicon-m-arrow-path')->color('gray')
                ->visible(fn () => CloudflareClient::enabled() && auth()->user()->isAdmin())
                ->action(function (CloudflareSync $sync): void {
                    $result = $sync->run();
                    $result['error']
                        ? Notification::make()->danger()->title('Could not sync')->body($result['error'])->send()
                        : Notification::make()->success()->title("{$result['hostnames']} subdomains, {$result['tunnels']} tunnels")->body(implode(' ', $result['warnings']) ?: null)->send();
                }),
            Action::make('setUp')->label('Set up Cloudflare')->url(CloudflareSettings::getUrl())
                ->visible(fn () => ! CloudflareClient::enabled() && auth()->user()->isAdmin()),
        ];
    }

    /** One screen to say whose each tunnel and domain is. Subdomains follow. */
    private function linkAction(): Action
    {
        $telcos = fn () => Telco::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
        $choices = fn (Collection $items, string $kind, \Closure $label) => $items->map(fn ($item) => Select::make("{$kind}.{$item->id}")->label($item->name)
            ->options($telcos)->searchable()->placeholder('Not linked')->helperText($label($item)))->all();

        return Action::make('link')->label('Link tunnels and domains')->icon('heroicon-m-link')
            ->visible(fn () => auth()->user()->isAdmin() && (CloudflareTunnel::exists() || CloudflareZone::exists()))
            ->modalHeading('Whose is each tunnel and domain?')->modalWidth('3xl')->modalSubmitActionLabel('Save')
            ->modalDescription('Subdomains follow their tunnel\'s company, or else their domain\'s. Suggestions come from the names: check them before saving.')
            ->fillForm(function (): array {
                $telcos = Telco::where('is_active', true)->get();

                return [
                    'tunnels' => CloudflareTunnel::all()->mapWithKeys(fn (CloudflareTunnel $t) => [$t->id => $t->telco_id ?? self::suggest($t->name, $telcos)])->all(),
                    'zones' => CloudflareZone::all()->mapWithKeys(fn (CloudflareZone $z) => [$z->id => $z->telco_id ?? self::suggest($z->name, $telcos)])->all(),
                ];
            })
            ->schema(fn () => [
                Section::make('Tunnels')->columns(2)->schema($choices(CloudflareTunnel::withCount('hostnames')->orderBy('name')->get(), 'tunnels',
                    fn (CloudflareTunnel $t) => $t->statusLabel().' · '.$t->hostnames_count.' '.Str::plural('subdomain', $t->hostnames_count))),
                Section::make('Domains')->columns(2)->collapsible()->schema($choices(CloudflareZone::withCount('hostnames')->orderBy('name')->get(), 'zones',
                    fn (CloudflareZone $z) => $z->hostnames_count.' '.Str::plural('subdomain', $z->hostnames_count))),
            ])
            ->action(function (array $data): void {
                foreach ($data['tunnels'] ?? [] as $id => $telcoId) {
                    CloudflareTunnel::whereKey($id)->update(['telco_id' => $telcoId ?: null]);
                }

                foreach ($data['zones'] ?? [] as $id => $telcoId) {
                    CloudflareZone::whereKey($id)->update(['telco_id' => $telcoId ?: null]);
                }

                CloudflareHostname::refreshCompanies();
                Notification::make()->success()->title('Linked')->send();
            });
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
        return DomainTable::configure($table->query(CloudflareHostname::query()), withCompany: true)
            ->defaultGroup('telco.name');
    }
}
