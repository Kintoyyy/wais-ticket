<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Support\DomainTable;
use App\Models\CloudflareHostname;
use App\Models\CloudflareTunnel;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The company's subdomains in Cloudflare, by the tunnel they go through. */
class DomainsRelationManager extends RelationManager
{
    protected static string $relationship = 'cloudflareHostnames';

    protected static ?string $title = 'Domains';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-globe-alt';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()->isStaff() && CloudflareHostname::where('telco_id', $ownerRecord->getKey())->exists();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        $tunnels = CloudflareTunnel::where('telco_id', $this->getOwnerRecord()->getKey())->orderBy('name')->get();

        return DomainTable::configure($table, withCompany: false)
            ->heading($tunnels->isEmpty() ? 'Subdomains' : 'Tunnels: '.$tunnels->map(fn (CloudflareTunnel $t) => "{$t->name} ({$t->statusLabel()})")->implode(', '))
            ->defaultGroup('tunnel.name');
    }
}
