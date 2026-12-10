<?php

namespace App\Filament\Admin\Resources\TicketResource\Pages;

use App\Enums\ChangeStatus;
use App\Enums\CloseReason;
use App\Enums\OutageStatus;
use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Filament\Admin\Resources\TicketResource;
use App\Filament\Support\Improve;
use App\Models\ChangeRequest;
use App\Models\IssueType;
use App\Models\Outage;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Pager\Pager;
use App\Services\Support\ChangeApprovals;
use App\Services\Support\Outages;
use App\Services\Tickets\TicketService;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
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
        return "{$this->getRecord()->number} · {$this->getRecord()->subject}";
    }

    #[On('ticket-updated')]
    public function refreshTicket(): void
    {
        $this->getRecord()->refresh();
    }

    protected function getHeaderActions(): array
    {
        $service = app(TicketService::class);

        return [
            Action::make('acknowledge')->label('I\'m on it')->icon('heroicon-m-phone-x-mark')->color('danger')
                ->visible(fn (Ticket $record) => Pager::isWaiting($record))
                ->action(fn (Ticket $record) => $this->attempt(fn () => $service->acknowledge($record, auth()->user()), 'The phones will stop ringing')),
            Action::make('take')->label('Assign to me')->icon('heroicon-m-hand-raised')
                ->visible(fn (Ticket $record) => $record->assignee_id !== auth()->id() && $record->status->isActive())
                ->action(fn (Ticket $record) => $this->attempt(fn () => $service->assign($record, auth()->user(), auth()->user()), 'Assigned to you')),
            Action::make('status')->label('Change status')->icon('heroicon-m-arrow-path')->color('gray')
                ->fillForm(fn (Ticket $record) => ['status' => $record->status->value, 'close_reason' => CloseReason::Fixed->value, 'resolution' => $record->resolution])
                ->schema([
                    Select::make('status')->options(TicketStatus::class)->required()->live(),
                    Select::make('close_reason')->label('Outcome')->options(CloseReason::class)
                        ->visible(fn (Get $get) => self::status($get('status'))?->isActive() === false)
                        ->required(),
                    TicketResource::resolutionField()->visible(fn (Get $get) => self::status($get('status'))?->isActive() === false),
                ])
                ->action(function (array $data, Ticket $record) use ($service): void {
                    $reason = $data['close_reason'] ?? null;
                    $reason = $reason instanceof CloseReason || $reason === null ? $reason : CloseReason::from($reason);
                    $this->attempt(fn () => $service->changeStatus($record, self::status($data['status']), auth()->user(), $reason, $data['resolution'] ?? null), 'Status updated');
                }),
            ActionGroup::make([
                Action::make('assign')->label('Assign to someone')->icon('heroicon-m-user')
                    ->fillForm(fn (Ticket $record) => ['assignee_id' => $record->assignee_id])
                    ->schema([
                        Select::make('assignee_id')->label('Assign to')->searchable()->placeholder('Nobody')
                            ->options(fn () => User::whereNull('telco_id')->whereIn('role', Role::staff())->where('is_active', true)->orderBy('name')->pluck('name', 'id')),
                    ])
                    ->action(fn (array $data, Ticket $record) => $this->attempt(
                        fn () => $service->assign($record, $data['assignee_id'] ? User::find($data['assignee_id']) : null, auth()->user()), 'Assignment updated')),
                Action::make('details')->label('Edit details')->icon('heroicon-m-pencil-square')
                    ->fillForm(fn (Ticket $record) => [...$record->attributesToArray(), 'resolution' => $record->resolution])
                    ->schema([
                        Select::make('issue_type_id')->label('Issue')->options(fn () => IssueType::orderBy('sort')->pluck('name', 'id')),
                        Select::make('severity')->options(Severity::class)->required(),
                        Select::make('type')->options(TicketType::class)->required(),
                        TicketResource::deviceSelect(fn () => $this->getRecord()->telco_id),
                        TextInput::make('subscribers_affected')->numeric()->minValue(0),
                        TextInput::make('telco_reference')->label("Company's own reference")->maxLength(255),
                        TextInput::make('vendor_reference')->label('Vendor ticket number')->maxLength(255),
                        TicketResource::resolutionField(),
                    ])
                    ->action(fn (array $data, Ticket $record) => $this->attempt(fn () => $service->updateDetails($record, $data, auth()->user()), 'Details updated')),
                Action::make('time')->label('Log time')->icon('heroicon-m-clock')
                    ->schema([
                        TextInput::make('minutes')->label('How many minutes?')->integer()->minValue(1)->maxValue(1440)->required(),
                        TextInput::make('note')->hintActions(Improve::actions())->label('What on?')->maxLength(255)
                            ->aiGuide('A few words on the work done in the logged time, starting with a verb.'),
                    ])
                    ->action(fn (array $data, Ticket $record) => $this->attempt(fn () => $service->logTime($record, (int) $data['minutes'], $data['note'] ?? null, auth()->user()), 'Time logged')),
                Action::make('askApproval')->label('Ask for approval')->icon('heroicon-m-hand-thumb-up')
                    ->visible(fn (Ticket $record) => $record->status->isActive() && ! $this->pendingChange($record))
                    ->modalDescription('Their manager gets an email and answers in the portal. The company sees everything you write here.')
                    ->schema([
                        TextInput::make('title')->hintActions(Improve::actions())->label('What do you want to do?')->placeholder('Upgrade RouterOS on core-router')->required()->maxLength(255)
                            ->aiGuide('A short title for a planned change that the company\'s manager must approve. Start with a verb and name the device.'),
                        ToggleButtons::make('risk')->inline()->required()->options(['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'])->colors(['low' => 'success', 'medium' => 'warning', 'high' => 'danger']),
                        Textarea::make('plan')->label('The steps, and what they will notice')->rows(4)->required()->maxLength(5000)
                            ->aiGuide('The plan for a change, read by the company\'s manager before they approve it. Numbered steps, one per line, then what their users will notice, such as downtime and how long it lasts.'),
                        Textarea::make('rollback_plan')->label('If it goes wrong, how do you undo it?')->rows(3)->required()->maxLength(5000)
                            ->aiGuide('How to undo the change if it goes wrong, read by the company\'s manager. Numbered steps, one per line.'),
                        DateTimePicker::make('starts_at')->label('Start')->seconds(false)->after('now')->requiredWith('ends_at'),
                        DateTimePicker::make('ends_at')->label('End')->seconds(false)->after('starts_at')->requiredWith('starts_at'),
                    ])
                    ->action(fn (array $data, Ticket $record) => $this->attempt(fn () => app(ChangeApprovals::class)->ask($record, $data, auth()->user()), 'Sent for approval')),
                Action::make('recordAnswer')->label('Record their answer')->icon('heroicon-m-phone')
                    ->visible(fn (Ticket $record) => ($change = $this->pendingChange($record)) && auth()->user()->can('decide', $change))
                    ->modalDescription('For when their manager answered by phone or chat.')
                    ->schema([
                        Radio::make('approve')->hiddenLabel()->required()->boolean('Approved', 'Not approved'),
                        TextInput::make('name')->label('Who answered?')->required()->maxLength(255),
                        Textarea::make('note')->rows(2)->maxLength(1000)
                            ->aiGuide('What the company\'s manager said when they answered by phone or chat, such as conditions or a preferred time. One or two sentences.'),
                    ])
                    ->action(fn (array $data, Ticket $record) => $this->attempt(
                        fn () => app(ChangeApprovals::class)->recordAnswer($this->pendingChange($record), (bool) $data['approve'], $data['name'], $data['note'] ?? null, auth()->user()), 'Answer recorded')),
                Action::make('cancelChange')->label('Cancel the planned work')->icon('heroicon-m-x-mark')->requiresConfirmation()
                    ->visible(fn (Ticket $record) => $this->pendingChange($record) !== null)
                    ->action(fn (Ticket $record) => $this->attempt(fn () => app(ChangeApprovals::class)->cancel($this->pendingChange($record), auth()->user()), 'Cancelled')),
                Action::make('outage')->label('Add to an outage')->icon('heroicon-m-megaphone')
                    ->visible(fn (Ticket $record) => $record->status->isActive() && ! $record->outage_id && Outage::where('status', '!=', OutageStatus::Resolved)->exists())
                    ->modalDescription('The company gets the latest update straight away.')
                    ->schema([Select::make('outage_id')->label('Outage')->required()->options(fn () => Outage::where('status', '!=', OutageStatus::Resolved)->latest('id')->pluck('title', 'id'))])
                    ->action(fn (array $data, Ticket $record) => $this->attempt(fn () => app(Outages::class)->addTickets(Outage::findOrFail($data['outage_id']), [$record->id], auth()->user()), 'Added to the outage')),
                Action::make('watch')->icon('heroicon-m-eye')
                    ->label(fn (Ticket $record) => $record->watchers()->whereKey(auth()->id())->exists() ? 'Stop watching' : 'Watch')
                    ->action(fn (Ticket $record) => $record->watchers()->toggle(auth()->id())),
                Action::make('merge')->label('Merge into another ticket')->icon('heroicon-m-arrows-pointing-in')
                    ->visible(fn (Ticket $record) => $record->merged_into_id === null)
                    ->modalDescription('This ticket closes as a duplicate, and its messages and files move to the other one. This cannot be undone.')
                    ->schema([
                        Select::make('target_id')->label('Merge into')->required()->searchable()
                            ->options(fn (Ticket $record) => Ticket::active()->where('telco_id', $record->telco_id)->whereKeyNot($record->id)->latest('id')->limit(100)->get()
                                ->mapWithKeys(fn (Ticket $t) => [$t->id => "{$t->number} · {$t->subject}"])),
                    ])
                    ->action(function (array $data, Ticket $record) use ($service): void {
                        $target = Ticket::findOrFail($data['target_id']);

                        if ($this->attempt(fn () => $service->merge($record, $target, auth()->user()), 'Tickets merged')) {
                            $this->redirect(TicketResource::getUrl('view', ['record' => $target]));
                        }
                    }),
                TicketResource::deleteAction(Action::make('delete'))
                    ->action(function (Ticket $record) use ($service): void {
                        $service->delete($record, auth()->user());
                        Notification::make()->success()->title("{$record->number} deleted")->send();
                        $this->redirect(TicketResource::getUrl());
                    }),
            ]),
        ];
    }

    private function pendingChange(Ticket $ticket): ?ChangeRequest
    {
        return $ticket->changeRequests()->where('status', ChangeStatus::Pending)->first();
    }

    private function attempt(\Closure $work, string $success): bool
    {
        try {
            $work();
        } catch (ValidationException $e) {
            Notification::make()->danger()->title($e->getMessage())->send();

            return false;
        }

        $this->getRecord()->refresh();
        Notification::make()->success()->title($success)->send();
        // The conversation shows history, so it needs to redraw too.
        $this->dispatch('ticket-changed');

        return true;
    }

    private static function status(mixed $value): ?TicketStatus
    {
        return $value instanceof TicketStatus ? $value : TicketStatus::tryFrom((string) $value);
    }
}
