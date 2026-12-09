<?php

namespace App\Filament\Portal\Resources\PersonResource\Pages;

use App\Filament\Portal\Resources\PersonResource;
use App\Filament\Support\DeletePerson;
use App\Filament\Support\TemporaryPasswordNotice;
use App\Models\User;
use App\Services\People\UserAccounts;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditPerson extends EditRecord
{
    protected static string $resource = PersonResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('verify')->label(fn (User $record) => $record->canBeInvited() ? 'Email invite again' : 'Send verification email')->color('gray')
                ->visible(fn (User $record) => $record->is_active && ! $record->email_verified_at)
                ->action(function (User $record): void {
                    app(UserAccounts::class)->sendVerification($record, auth()->user());
                    Notification::make()->success()->title("Sent to {$record->email}")->send();
                }),
            Action::make('resetPassword')->label('Reset password')->icon('heroicon-m-key')->color('gray')->requiresConfirmation()
                ->modalDescription('This signs them out everywhere and gives you a new temporary password to send them.')
                ->visible(fn (User $record) => $record->is_active && auth()->user()->can('resetPassword', $record))
                ->action(fn (User $record) => TemporaryPasswordNotice::send($record, app(UserAccounts::class)->resetPassword($record, auth()->user()))),
            DeletePerson::action()->after(fn () => $this->redirect(PersonResource::getUrl())),
        ];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(UserAccounts::class)->update($record, $data, auth()->user());
    }
}
