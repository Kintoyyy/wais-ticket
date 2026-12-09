<?php

namespace App\Filament\Portal\Resources\PersonResource\Pages;

use App\Filament\Portal\Resources\PersonResource;
use App\Filament\Support\TemporaryPasswordNotice;
use App\Services\People\UserAccounts;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePerson extends CreateRecord
{
    protected static string $resource = PersonResource::class;

    protected static ?string $title = 'Add a staff member';

    protected static bool $canCreateAnother = false;

    private ?string $temporaryPassword = null;

    protected function handleRecordCreation(array $data): Model
    {
        [$user, $this->temporaryPassword] = app(UserAccounts::class)->create($data, auth()->user());

        return $user;
    }

    protected function afterCreate(): void
    {
        TemporaryPasswordNotice::send($this->getRecord(), $this->temporaryPassword, isNew: true);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return null;
    }

    protected function getRedirectUrl(): string
    {
        return PersonResource::getUrl();
    }
}
