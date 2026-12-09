<?php

namespace App\Filament\Support;

use App\Filament\Admin\Resources\TicketResource;
use App\Models\InboundEmail;
use App\Models\IssueType;
use App\Models\Telco;
use App\Models\Ticket;
use App\Services\Mail\InboundMail;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Livewire\Component;

/** Puts an email on a ticket. */
class SortEmail
{
    /** @param  Closure(): InboundEmail  $email */
    public static function openTicket(Closure $email): Action
    {
        return Action::make('ticket')->label('Open a ticket')->icon('heroicon-m-ticket')
            ->schema([
                Select::make('telco_id')->label('Company')->required()->searchable()->options(fn () => Telco::where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                Select::make('issue_type_id')->label('Issue')->options(fn () => IssueType::where('is_active', true)->where('in_scope', true)->orderBy('sort')->pluck('name', 'id')),
            ])
            ->action(function (Action $action, array $data, Component $livewire) use ($email): void {
                $ticket = app(InboundMail::class)->openTicket($action->evaluate($email), $data, auth()->user());
                $livewire->redirect(TicketResource::getUrl('view', ['record' => $ticket]));
            });
    }

    /** @param  Closure(): InboundEmail  $email */
    public static function addToTicket(Closure $email): Action
    {
        return Action::make('existing')->label('Add to a ticket')->icon('heroicon-m-link')
            ->modalDescription('It is added as an internal note, because we cannot be sure who sent it.')
            ->schema([PickTicket::field()])
            ->action(function (Action $action, array $data, Component $livewire) use ($email): void {
                $ticket = Ticket::findOrFail($data['ticket_id']);
                app(InboundMail::class)->addToTicket($action->evaluate($email), $ticket, auth()->user());
                $livewire->redirect(TicketResource::getUrl('view', ['record' => $ticket]));
            });
    }
}
