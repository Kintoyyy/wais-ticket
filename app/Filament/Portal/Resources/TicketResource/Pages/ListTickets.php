<?php

namespace App\Filament\Portal\Resources\TicketResource\Pages;

use App\Enums\TicketStatus;
use App\Filament\Portal\Resources\TicketResource;
use App\Models\Ticket;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;

    public function getSubheading(): string
    {
        return auth()->user()->telco->name;
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Report a problem')->icon('heroicon-m-plus')->size('lg')];
    }

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('Open')->modifyQueryUsing(fn (Builder $query) => $query->active()),
            'reply' => Tab::make('Needs your reply')->badge(Ticket::where('status', TicketStatus::WaitingTelco)->count() ?: null)->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', TicketStatus::WaitingTelco)),
            'done' => Tab::make('Done')->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', [TicketStatus::Resolved, TicketStatus::Closed])),
        ];
    }
}
