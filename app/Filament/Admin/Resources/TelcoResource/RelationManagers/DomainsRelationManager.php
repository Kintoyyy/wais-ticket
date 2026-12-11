<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Models\CloudflareHostname;
use App\Models\CloudflareTunnel;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Quick links to every subdomain of the company, and where each goes. */
class DomainsRelationManager extends RelationManager
{
    protected static string $relationship = 'cloudflareHostnames';

    protected static ?string $title = 'Domains';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-globe-alt';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()->isStaff() && CloudflareHostname::where('telco_id', $ownerRecord->getKey())->exists();
    }

    public function table(Table $table): Table
    {
        $tunnels = CloudflareTunnel::where('telco_id', $this->getOwnerRecord()->getKey())->orderBy('name')->get();
        $openActions = $tunnels
            ->filter(fn (CloudflareTunnel $tunnel): bool => filled($tunnel->dashboardUrl()))
            ->map(fn (CloudflareTunnel $tunnel): Action => Action::make("cloudflare_tunnel_{$tunnel->id}")
                ->label($tunnels->count() === 1 ? 'Open in Cloudflare' : "Open {$tunnel->name}")
                ->icon('heroicon-m-arrow-top-right-on-square')
                ->iconPosition('after')
                ->color('gray')
                ->url($tunnel->dashboardUrl(), shouldOpenInNewTab: true))
            ->values()
            ->all();

        return $table
            ->heading($tunnels->isEmpty() ? 'Subdomains' : 'Tunnels: '.$tunnels->map(fn (CloudflareTunnel $t) => "{$t->name} ({$t->statusLabel()})")->implode(', '))
            ->headerActions($openActions)
            ->modifyQueryUsing(fn (Builder $query) => $query->with('tunnel'))
            ->defaultSort('name')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Subdomain')->searchable(['name', 'service', 'content'])->sortable()->weight('medium')
                    ->url(fn (CloudflareHostname $r) => $r->url(), shouldOpenInNewTab: true)->color(fn (CloudflareHostname $r) => $r->url() ? 'primary' : null)
                    ->icon(fn (CloudflareHostname $r) => $r->url() ? 'heroicon-m-arrow-top-right-on-square' : null)->iconPosition('after'),
                TextColumn::make('goesTo')->label('Goes to')->fontFamily(FontFamily::Mono)->size(TextSize::Small)->color('gray')
                    ->state(fn (CloudflareHostname $r) => $r->target() ?? ($r->tunnel && ! $r->tunnel->remote_config ? 'in the tunnel\'s config file' : null))
                    ->placeholder('—')->copyable()->copyMessage('Copied'),
                TextColumn::make('tunnel.name')->label('Tunnel')->badge()->placeholder('No tunnel')
                    ->color(fn (CloudflareHostname $r) => $r->tunnel?->statusColor() ?? 'gray')
                    ->url(fn (CloudflareHostname $r) => $r->tunnel?->dashboardUrl(), shouldOpenInNewTab: true)
                    ->icon(fn (CloudflareHostname $r) => $r->tunnel?->dashboardUrl() ? 'heroicon-m-arrow-top-right-on-square' : null)->iconPosition('after')
                    ->tooltip(fn (CloudflareHostname $r) => $r->tunnel ? $r->tunnel->statusLabel().($r->tunnel->connectors ? ", {$r->tunnel->connectors} ".str('connection')->plural($r->tunnel->connectors) : '') : null),
            ]);
    }
}
