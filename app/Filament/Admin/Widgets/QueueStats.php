<?php

namespace App\Filament\Admin\Widgets;

use App\Enums\Severity;
use App\Filament\Admin\Resources\MonitorAlertResource;
use App\Filament\Admin\Resources\TicketResource;
use App\Models\MonitorAlert;
use App\Models\Ticket;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class QueueStats extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected ?string $pollingInterval = '30s';

    protected function getStats(): array
    {
        $tab = fn (string $tab) => TicketResource::getUrl('index', ['tab' => $tab]);
        $urgent = Ticket::active()->whereIn('severity', [Severity::S1, Severity::S2])->count();
        $late = Ticket::late()->count();
        $unassigned = Ticket::active()->whereNull('assignee_id')->count();

        return [
            Stat::make('Urgent', $urgent)->color($urgent ? 'danger' : 'success')->description('S1 and S2 still open')->url($tab('urgent')),
            Stat::make('Late', $late)->color($late ? 'danger' : 'success')->description('Past a reply or fix target')->url($tab('late')),
            Stat::make('Assigned to me', Ticket::active()->where('assignee_id', auth()->id())->count())->url($tab('mine')),
            Stat::make('Unassigned', $unassigned)->color($unassigned ? 'warning' : 'success')->url($tab('unassigned')),
            Stat::make('All open', Ticket::active()->count())->url($tab('active')),
            Stat::make('Open LibreNMS alerts', MonitorAlert::whereNotNull('open_key')->whereHas('telco', fn ($q) => $q->where('is_active', true))->count())->url(MonitorAlertResource::getUrl()),
        ];
    }
}
