<?php

namespace App\Filament\Portal\Resources\TicketResource\Pages;

use App\Enums\ChangeStatus;
use App\Enums\CloseReason;
use App\Enums\TicketStatus;
use App\Filament\Portal\Resources\TicketResource;
use App\Models\ChangeRequest;
use App\Models\Ticket;
use App\Services\Support\ChangeApprovals;
use App\Services\Tickets\TicketService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\On;

class ViewTicket extends ViewRecord
{
    protected static string $resource = TicketResource::class;

    /** Leaves more room for the conversation. */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getTitle(): string
    {
        return $this->getRecord()->subject;
    }

    public function getSubheading(): string
    {
        return "{$this->getRecord()->number} · {$this->getRecord()->status->portalLabel()}";
    }

    #[On('ticket-updated')]
    public function refreshTicket(): void
    {
        $this->getRecord()->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->answer('approve', 'Approve', true)->icon('heroicon-m-check')->color('success')
                ->schema([Textarea::make('note')->label('Anything we should know?')->rows(2)->maxLength(1000)
                    ->aiGuide('A short note from the manager approving a planned change, such as a condition or a better time.')]),
            $this->answer('decline', 'Decline', false)->icon('heroicon-m-x-mark')->color('danger')
                ->schema([Textarea::make('note')->label('Why not?')->rows(2)->required()->maxLength(1000)
                    ->aiGuide('Why the manager is declining a planned change, and what would make it acceptable, if the text says.')]),
            Action::make('rate')->label(fn (Ticket $record) => $record->rating ? 'Change your rating' : 'Rate our help')->icon('heroicon-m-star')
                ->visible(fn (Ticket $record) => ! $record->status->isActive() && ! $record->merged_into_id)
                ->fillForm(fn (Ticket $record) => ['stars' => $record->rating, 'comment' => $record->rating_comment])
                ->schema([
                    ToggleButtons::make('stars')->label('How did we do?')->inline()->required()
                        ->options([1 => '1 · Bad', 2 => '2', 3 => '3 · OK', 4 => '4', 5 => '5 · Great']),
                    Textarea::make('comment')->label('Anything to add?')->rows(3)->maxLength(2000)
                        ->aiGuide('Feedback on how our support team handled a ticket. Keep the writer\'s opinion, whether good or bad.'),
                ])
                ->action(function (array $data, Ticket $record): void {
                    app(TicketService::class)->rate($record, (int) $data['stars'], $data['comment'] ?? null, auth()->user());
                    Notification::make()->success()->title('Thank you!')->send();
                }),
            Action::make('fixed')->label('It is fixed now')->icon('heroicon-m-check')->requiresConfirmation()
                ->color(fn (Ticket $record) => $this->pendingChange($record) ? 'gray' : 'success')
                ->modalDescription('This marks the ticket as done. Replying opens it again.')
                ->visible(fn (Ticket $record) => $record->status->isActive())
                ->action(function (Ticket $record): void {
                    app(TicketService::class)->changeStatus($record, TicketStatus::Resolved, auth()->user(), CloseReason::Fixed);
                    Notification::make()->success()->title('Marked as fixed. Thank you!')->send();
                    $this->dispatch('ticket-changed');
                }),
        ];
    }

    private function answer(string $name, string $label, bool $approve): Action
    {
        return Action::make($name)->label($label)
            ->visible(fn (Ticket $record) => ($change = $this->pendingChange($record)) && auth()->user()->can('decide', $change))
            ->modalHeading(fn (Ticket $record) => "{$label}: {$this->pendingChange($record)?->title}")
            ->action(function (array $data, Ticket $record) use ($approve): void {
                try {
                    app(ChangeApprovals::class)->decide($this->pendingChange($record), $approve, $data['note'] ?? null, auth()->user());
                } catch (ValidationException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title($approve ? 'Approved. We will go ahead.' : 'Declined. We will not do it.')->send();
                $this->dispatch('ticket-changed');
            });
    }

    private function pendingChange(Ticket $ticket): ?ChangeRequest
    {
        return $ticket->changeRequests()->where('status', ChangeStatus::Pending)->first();
    }
}
