<?php

namespace App\Filament\Support;

use App\Enums\TicketStatus;
use App\Models\User;
use App\Services\People\UserAccounts;
use Filament\Actions\Action;
use Filament\Notifications\Notification;

class DeletePerson
{
    public static function action(): Action
    {
        return Action::make('deletePerson')->label('Delete')->icon('heroicon-m-trash')->color('danger')->requiresConfirmation()
            ->visible(fn (User $record) => auth()->user()->can('delete', $record))
            ->modalHeading(fn (User $record) => "Delete {$record->name}?")
            ->modalDescription(function (User $record): string {
                $open = $record->isStaff() ? $record->assignedTickets()->whereIn('status', TicketStatus::active())->count() : 0;

                return 'They can no longer sign in. Their name stays on past tickets. This cannot be undone.'
                    .($open ? ' Their '.str('open ticket')->plural($open, prependCount: true).' will need a new person.' : '');
            })
            ->modalSubmitActionLabel('Delete')
            ->action(function (User $record): void {
                app(UserAccounts::class)->delete($record, auth()->user());
                Notification::make()->success()->title("{$record->name} was deleted")->send();
            });
    }
}
