<?php

namespace App\Filament\Admin\Pages;

use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Models\LibrenmsConnection;
use App\Models\MaintenanceWindow;
use App\Models\Ticket;
use Filament\Pages\Page;

class ShiftHandover extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static string|\UnitEnum|null $navigationGroup = 'Support';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.shift-handover';

    protected ?string $subheading = 'What the next shift is taking over.';

    protected function getViewData(): array
    {
        $tickets = fn () => Ticket::active()->with(['telco', 'assignee', 'messages' => fn ($q) => $q->latest('id')])->orderBy('severity')->orderBy('last_activity_at');
        $urgent = $tickets()->whereIn('severity', [Severity::S1, Severity::S2])->get();
        $waiting = [TicketStatus::WaitingTelco, TicketStatus::WaitingVendor];
        $rest = fn () => $tickets()->whereNotIn('severity', [Severity::S1, Severity::S2]);

        return [
            'groups' => [
                'Urgent' => $urgent,
                'Not started' => $rest()->where('status', TicketStatus::New)->get(),
                'Being worked on' => $rest()->whereIn('status', [TicketStatus::Open, TicketStatus::InProgress])->get(),
                'Waiting on someone' => $rest()->whereIn('status', $waiting)->get(),
            ],
            'unreachable' => LibrenmsConnection::with('telco')->monitored()->whereNotNull('failing_since')->get(),
            'maintenance' => MaintenanceWindow::with('telco')->whereHas('telco', fn ($q) => $q->where('is_active', true))->where('ends_at', '>=', now())->where('starts_at', '<=', now()->addDay())->orderBy('starts_at')->get(),
            'timezone' => config('app.display_timezone'),
        ];
    }
}
