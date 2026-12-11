<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\TicketResource;
use App\Models\Ticket;
use App\Models\TicketMessage;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

class MyTickets extends TableWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = ['default' => 'full', 'xl' => 1];

    public function table(Table $table): Table
    {
        // The last thing said to or by the company, leaving out our own notes.
        $lastSender = TicketMessage::select('users.telco_id')->join('users', 'users.id', '=', 'ticket_messages.user_id')
            ->whereColumn('ticket_messages.ticket_id', 'tickets.id')->where('ticket_messages.is_internal', false)->whereNull('ticket_messages.unsent_at')->orderByDesc('ticket_messages.id')->limit(1);

        return $table
            ->heading('Assigned to me')
            ->query(Ticket::active()->where('assignee_id', auth()->id())->select('tickets.*')->selectSub($lastSender, 'last_sender_telco')->with('telco'))
            ->defaultSort(fn (Builder $query) => $query->orderBy('severity')->orderByDesc('last_activity_at'))->poll('15s')
            ->paginated([5, 10, 25])->defaultPaginationPageOption(5)
            ->recordUrl(fn (Ticket $record) => TicketResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Nothing assigned to you')->emptyStateDescription(null)->emptyStateIcon('heroicon-o-check-circle')
            ->columns([
                TextColumn::make('subject')->limit(50)->wrap()->weight('medium')
                    ->description(fn (Ticket $record) => "{$record->telco->code} · {$record->number}".($record->last_sender_telco ? ' · They replied' : '')),
                TextColumn::make('severity')->badge()->formatStateUsing(fn (Ticket $record) => strtoupper($record->severity->value))->tooltip(fn (Ticket $record) => $record->severity->getLabel()),
                TextColumn::make('status')->badge(),
                TextColumn::make('last_activity_at')->label('Last activity')->since()->dateTimeTooltip()->visibleFrom('md'),
            ]);
    }
}
