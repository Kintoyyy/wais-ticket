<?php

namespace App\Filament\Admin\Pages\Settings;

use App\Filament\Admin\Clusters\SettingsCluster;
use App\Filament\Admin\Resources\TelcoResource;
use App\Models\Telco;
use App\Models\ToolConnection;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/** Which companies' servers we are connected to. */
class Connections extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $cluster = SettingsCluster::class;

    protected static ?string $slug = 'connections';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-signal';

    protected static ?int $navigationSort = 5;

    protected ?string $subheading = 'Each company\'s LibreNMS, Oxidized and Proxmox. Open a company to add or change its address and key.';

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        $tool = fn (string $kind, string $name) => TextColumn::make($kind)->label($name)->badge()
            ->state(fn (Telco $record) => match ($record->toolConnections->firstWhere('kind', $kind)?->is_enabled) {
                true => 'On',
                false => 'Off',
                default => 'Not set up',
            })->color(fn (string $state) => $state === 'On' ? 'success' : 'gray');

        return $table
            ->query(Telco::where('is_active', true)->with(['librenmsConnection', 'toolConnections']))
            ->defaultSort('name')
            ->recordUrl(fn (Telco $record) => TelcoResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No companies yet')
            ->columns([
                TextColumn::make('name')->label('Company')->searchable(),
                TextColumn::make('librenms')->label('LibreNMS')->badge()
                    ->state(fn (Telco $record) => match (true) {
                        ! $record->librenmsConnection => 'Not set up',
                        ! $record->librenmsConnection->is_enabled => 'Off',
                        $record->librenmsConnection->failing_since !== null => 'Not answering',
                        default => 'On',
                    })
                    ->color(fn (string $state) => ['On' => 'success', 'Not answering' => 'danger'][$state] ?? 'gray'),
                $tool(ToolConnection::OXIDIZED, 'Oxidized'),
                $tool(ToolConnection::PROXMOX, 'Proxmox'),
            ]);
    }
}
