<?php

namespace App\Filament\Admin\Resources\TicketResource\Pages;

use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\Ticket;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Log a ticket')->icon('heroicon-m-plus')];
    }

    public function getTabs(): array
    {
        return [
            'active' => Tab::make('All open')->modifyQueryUsing(fn (Builder $query) => $query->active()),
            'mine' => Tab::make('Mine')->badge(Ticket::active()->where('assignee_id', auth()->id())->count() ?: null)
                ->modifyQueryUsing(fn (Builder $query) => $query->active()->where('assignee_id', auth()->id())),
            'unassigned' => Tab::make('Unassigned')->badge(Ticket::active()->whereNull('assignee_id')->count() ?: null)->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->active()->whereNull('assignee_id')),
            'urgent' => Tab::make('Urgent')->badge(Ticket::active()->whereIn('severity', [Severity::S1, Severity::S2])->count() ?: null)->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->active()->whereIn('severity', [Severity::S1, Severity::S2])),
            'late' => Tab::make('Late')->badge(Ticket::late()->count() ?: null)->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->late()),
            'waiting' => Tab::make('Waiting')
                ->modifyQueryUsing(fn (Builder $query) => $query->active()->whereIn('status', [TicketStatus::WaitingTelco, TicketStatus::WaitingVendor])),
            'done' => Tab::make('Done')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', [TicketStatus::Resolved, TicketStatus::Closed])),
        ];
    }
}
