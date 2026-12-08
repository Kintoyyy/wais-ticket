<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\Ticket;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class NewTickets extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = ['default' => 'full', 'xl' => 1];

    public function table(Table $table): Table
    {
        return $table
            ->heading('New tickets')->description('Nobody has started on these yet.')
            ->query(Ticket::active()->where('status', TicketStatus::New)->with(['telco', 'assignee']))
            ->defaultSort('id', 'desc')->poll('15s')
            ->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->recordUrl(fn (Ticket $record) => TicketResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('No new tickets')->emptyStateDescription(null)->emptyStateIcon('heroicon-o-check-circle')
            ->columns([
                TextColumn::make('subject')->limit(50)->wrap()->weight('medium')
                    ->description(fn (Ticket $record) => "{$record->telco->code} · {$record->number} · ".($record->assignee?->name ?? 'Nobody yet')),
                TextColumn::make('severity')->badge()->formatStateUsing(fn (Ticket $record) => strtoupper($record->severity->value))->tooltip(fn (Ticket $record) => $record->severity->getLabel()),
                TextColumn::make('created_at')->label('Opened')->since()->dateTimeTooltip(),
            ]);
    }
}
