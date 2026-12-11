<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Admin\Resources\TicketResource;
use App\Livewire\CompanyTimeline;
use App\Models\Ticket;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Livewire;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;

class TicketsRelationManager extends RelationManager
{
    protected static string $relationship = 'tickets';

    protected static ?string $title = 'Tickets';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-ticket';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Activity timeline')->icon('heroicon-o-chart-bar-square')->collapsible()->persistCollapsed()->id('timeline')
                    ->description('LibreNMS alerts, recoveries, tickets, outages and planned work over time.')
                    ->schema([Livewire::make(CompanyTimeline::class, ['record' => $this->getOwnerRecord()])->key('timeline')]),
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('ticket')
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (Ticket $record) => TicketResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('number')->searchable(),
                TextColumn::make('subject')->searchable()->limit(60),
                TextColumn::make('severity')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('Nobody yet'),
                TextColumn::make('created_at')->label('Opened')->since(),
            ]);
    }
}
