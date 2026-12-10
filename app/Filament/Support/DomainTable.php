<?php

namespace App\Filament\Support;

use App\Models\CloudflareHostname;
use App\Models\CloudflareTunnel;
use App\Models\Telco;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Subdomains, with the tunnel and service behind each. Used on the Domains page and on each company. */
class DomainTable
{
    public static function configure(Table $table, bool $withCompany): Table
    {
        $isAdmin = fn () => auth()->user()->isAdmin();
        $company = fn () => Select::make('telco_id')->label('Company')->options(fn () => Telco::where('is_active', true)->orderBy('name')->pluck('name', 'id'))->searchable()
            ->placeholder('Follow its tunnel or domain')->helperText('Leave it empty to follow its tunnel\'s company, or else its domain\'s.');
        $pick = function (Collection $records, ?int $telcoId): void {
            foreach ($records as $record) {
                $record->update(['telco_id' => $telcoId, 'telco_picked' => $telcoId !== null]);
            }

            CloudflareHostname::refreshCompanies();
            Notification::make()->success()->title('Saved')->send();
        };

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['tunnel', 'zone', 'telco']))
            ->defaultSort('name')
            ->paginated([25, 50, 100, 'all'])->defaultPaginationPageOption(100)
            ->emptyStateHeading('No subdomains')->emptyStateDescription($withCompany ? 'Sync with Cloudflare, then link tunnels and domains to companies.' : 'Link this company\'s tunnels or domains on the Domains page.')
            ->groups([
                Group::make('telco.name')->label('Company')->getTitleFromRecordUsing(fn (CloudflareHostname $r) => $r->telco?->name ?? 'Not linked yet'),
                Group::make('tunnel.name')->label('Tunnel')->getTitleFromRecordUsing(fn (CloudflareHostname $r) => $r->tunnel ? "{$r->tunnel->name} · {$r->tunnel->statusLabel()}" : 'Not through a tunnel'),
                Group::make('zone.name')->label('Domain'),
            ])
            ->columns([
                TextColumn::make('name')->label('Subdomain')->searchable(['name', 'service', 'content'])->sortable()->weight('medium')
                    ->url(fn (CloudflareHostname $r) => $r->url(), shouldOpenInNewTab: true)->color(fn (CloudflareHostname $r) => $r->url() ? 'primary' : null)
                    ->icon(fn (CloudflareHostname $r) => $r->url() ? 'heroicon-m-arrow-top-right-on-square' : null)->iconPosition('after')
                    ->copyable()->copyableState(fn (CloudflareHostname $r) => $r->name)->copyMessage('Copied')
                    ->description(fn (CloudflareHostname $r) => $r->target() ? '→ '.$r->target() : ($r->tunnel && ! $r->tunnel->remote_config ? '→ set in the tunnel\'s config file' : null)),
                TextColumn::make('tunnel.name')->label('Tunnel')->badge()->placeholder('No tunnel')
                    ->color(fn (CloudflareHostname $r) => $r->tunnel?->statusColor() ?? 'gray')
                    ->description(fn (CloudflareHostname $r) => $r->tunnel ? $r->tunnel->statusLabel().($r->tunnel->connectors ? ", {$r->tunnel->connectors} ".str('connection')->plural($r->tunnel->connectors) : '') : null),
                TextColumn::make('telco.name')->label('Company')->placeholder('Not linked')->visible($withCompany)
                    ->description(fn (CloudflareHostname $r) => $r->telco_picked ? 'Picked by hand' : null),
                TextColumn::make('type')->label('Record')->badge()->color('gray')->toggleable(isToggledHiddenByDefault: true)
                    ->description(fn (CloudflareHostname $r) => $r->proxied ? 'Proxied' : 'DNS only'),
            ])
            ->filters(array_values(array_filter([
                $withCompany ? SelectFilter::make('telco_id')->label('Company')->options(fn () => Telco::orderBy('name')->pluck('name', 'id'))->searchable() : null,
                $withCompany ? TernaryFilter::make('linked')->label('Linked to a company')->queries(true: fn (Builder $q) => $q->whereNotNull('telco_id'), false: fn (Builder $q) => $q->whereNull('telco_id')) : null,
                SelectFilter::make('cloudflare_tunnel_id')->label('Tunnel')->options(fn () => CloudflareTunnel::orderBy('name')->pluck('name', 'id'))->searchable(),
                TernaryFilter::make('tunneled')->label('Through a tunnel')->queries(true: fn (Builder $q) => $q->whereNotNull('cloudflare_tunnel_id'), false: fn (Builder $q) => $q->whereNull('cloudflare_tunnel_id')),
            ])))
            ->recordActions([
                Action::make('company')->label('Company')->icon('heroicon-m-building-office')->color('gray')->visible($isAdmin)
                    ->fillForm(fn (CloudflareHostname $r) => ['telco_id' => $r->telco_picked ? $r->telco_id : null])
                    ->schema(fn () => [$company()])
                    ->action(fn (CloudflareHostname $record, array $data) => $pick(new Collection([$record]), $data['telco_id'] ? (int) $data['telco_id'] : null)),
            ])
            ->toolbarActions([
                BulkAction::make('company')->label('Set company')->icon('heroicon-m-building-office')->visible($isAdmin)
                    ->schema(fn () => [$company()])
                    ->action(fn (Collection $records, array $data) => $pick($records, $data['telco_id'] ? (int) $data['telco_id'] : null)),
            ]);
    }
}
