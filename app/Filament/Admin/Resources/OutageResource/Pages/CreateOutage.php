<?php

namespace App\Filament\Admin\Resources\OutageResource\Pages;

use App\Filament\Admin\Resources\OutageResource;
use App\Services\Support\Outages;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateOutage extends CreateRecord
{
    protected static string $resource = OutageResource::class;

    protected static ?string $title = 'Announce an outage';

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Send to all of them');
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(Outages::class)->open($data['title'], $data['body'], $data['ticket_ids'], auth()->user());
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
        }
    }

    protected function getRedirectUrl(): string
    {
        return OutageResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
