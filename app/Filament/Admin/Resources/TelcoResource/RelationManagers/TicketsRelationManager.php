<?php

namespace App\Filament\Admin\Resources\TelcoResource\RelationManagers;

use App\Filament\Admin\Resources\TicketResource;
use App\Models\Ticket;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TicketsRelationManager extends RelationManager
{
    protected static string $relationship = 'tickets';

    protected static ?string $title = 'Tickets';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-ticket';

    public function isReadOnly(): bool
    {
        return false;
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
