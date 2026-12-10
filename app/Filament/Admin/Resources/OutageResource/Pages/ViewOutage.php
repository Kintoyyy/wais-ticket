<?php

namespace App\Filament\Admin\Resources\OutageResource\Pages;

use App\Enums\OutageStatus;
use App\Filament\Admin\Resources\OutageResource;
use App\Models\Outage;
use App\Services\Support\Outages;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;

class ViewOutage extends ViewRecord
{
    protected static string $resource = OutageResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->title;
    }

    protected function getHeaderActions(): array
    {
        $service = app(Outages::class);
        $count = fn (Outage $record) => $service->openTickets($record)->count();

        return [
            Action::make('update')->label('Post an update')->icon('heroicon-m-megaphone')
                ->modalDescription(fn (Outage $record) => "Goes to {$count($record)} open tickets. Choosing Resolved also marks them as fixed.")
                ->fillForm(fn (Outage $record) => ['status' => $record->status->value])
                ->schema([Select::make('status')->options(OutageStatus::class)->required(), OutageResource::updateField()->label('Update')])
                ->action(fn (array $data, Outage $record, Action $action) => $this->attempt($action, 'Update sent', fn () => $service->post(
                    $record, $data['status'] instanceof OutageStatus ? $data['status'] : OutageStatus::from($data['status']), $data['body'], auth()->user()))),
            Action::make('add')->label('Add tickets')->icon('heroicon-m-plus')->color('gray')
                ->visible(fn (Outage $record) => $record->status !== OutageStatus::Resolved)
                ->modalDescription('They get the latest update straight away.')
                ->schema([OutageResource::ticketSelect()->label('Tickets')->required()])
                ->action(fn (array $data, Outage $record, Action $action) => $this->attempt($action, 'Tickets added', fn () => $service->addTickets($record, $data['ticket_ids'], auth()->user()))),
            Action::make('cause')->label('Record the cause')->icon('heroicon-m-pencil-square')->color('gray')
                ->modalDescription('Only we see this.')
                ->fillForm(fn (Outage $record) => ['root_cause' => $record->root_cause])
                ->schema([Textarea::make('root_cause')->label('What caused it, and how do we stop it happening again?')->rows(4)->maxLength(5000)
                    ->aiGuide('The root cause of an outage, then what will stop it happening again. It may be shown to the affected companies, so name no company.')])
                ->action(fn (array $data, Outage $record) => $record->update($data)),
        ];
    }

    private function attempt(Action $action, string $success, \Closure $work): void
    {
        try {
            $work();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title($e->getMessage())->persistent()->send();
            $action->halt();
        }

        $this->getRecord()->refresh();
        Notification::make()->success()->title($success)->send();
    }
}
