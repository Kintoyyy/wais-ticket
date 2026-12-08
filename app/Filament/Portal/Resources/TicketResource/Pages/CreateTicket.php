<?php

namespace App\Filament\Portal\Resources\TicketResource\Pages;

use App\Enums\TicketSource;
use App\Filament\Portal\Resources\TicketResource;
use App\Filament\Support\Attachments;
use App\Models\IssueType;
use App\Services\Tickets\TicketService;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateTicket extends CreateRecord
{
    protected static string $resource = TicketResource::class;

    protected static ?string $title = 'Report a problem';

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Send')->icon('heroicon-m-paper-airplane')
            ->visible(fn () => IssueType::find($this->data['issue_type_id'] ?? null)?->in_scope === true);
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(TicketService::class)->create($data, TicketSource::Portal, auth()->user(), Attachments::from($data));
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["data.{$k}" => $m])->all());
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return "Sent. Your ticket number is {$this->getRecord()->number}.";
    }

    protected function getRedirectUrl(): string
    {
        return TicketResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
