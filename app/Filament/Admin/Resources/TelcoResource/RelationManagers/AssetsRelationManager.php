<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Admin\Resources\AssetResource;
use App\Models\Asset;
use App\Models\LibrenmsConnection;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class AssetsRelationManager extends RelationManager
{
    protected static string $relationship = 'assets';

    protected static ?string $title = 'Devices';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-server-stack';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return AssetResource::form($schema);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('device')
            ->modifyQueryUsing(fn ($query) => $query->whereNull('archived_at')->with(['site', 'connection']))
            ->defaultSort('name')
            ->recordUrl(fn (Asset $record) => AssetResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (Asset $record) => $record->ip),
                TextColumn::make('os')->label('Type'),
                TextColumn::make('hardware'),
                TextColumn::make('site.name'),
                IconColumn::make('is_up')->label('Up')->boolean()->placeholder('Unknown'),
                IconColumn::make('supported')->boolean()->state(fn (Asset $record) => $record->isInScope()),
            ])
            ->description(fn () => $this->source())
            ->headerActions([
                AssetResource::syncAction(fn () => LibrenmsConnection::where('telco_id', $this->getOwnerRecord()->getKey())),
                CreateAction::make(),
            ])
            ->recordActions([AssetResource::librenmsAction(), EditAction::make()]);
    }

    private function source(): string
    {
        $connection = $this->getOwnerRecord()->librenmsConnection()->first();

        return match (true) {
            ! $connection?->is_enabled => 'Connect LibreNMS to add devices automatically.',
            ! $connection->devices_synced_at => 'Waiting for the first list from LibreNMS.'.($connection->last_error ? " {$connection->last_error}" : ''),
            default => "Added automatically from LibreNMS. Last updated {$connection->devices_synced_at->diffForHumans()}.".($connection->last_error ? " {$connection->last_error}" : ''),
        };
    }
}
