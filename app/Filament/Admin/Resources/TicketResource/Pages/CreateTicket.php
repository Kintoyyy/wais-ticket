<?php

namespace App\Filament\Admin\Resources\TicketResource\Pages;

use App\Enums\TicketSource;
use App\Filament\Admin\Resources\TicketResource;
use App\Filament\Support\Attachments;
use App\Services\Tickets\TicketService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    protected static ?string $title = 'Log a ticket';

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(TicketService::class)->create($data, TicketSource::from($data['source']), auth()->user(), Attachments::from($data));
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
        }
    }

    protected function getRedirectUrl(): string
    {
        return TicketResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
