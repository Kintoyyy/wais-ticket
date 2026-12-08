<?php

use App\Enums\ChangeStatus;
use App\Enums\Role;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket as StaffViewTicket;
use App\Filament\Portal\Resources\TicketResource\Pages\ViewTicket;
use App\Models\ChangeRequest;
use App\Models\MaintenanceWindow;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CompanyNotice;
use App\Services\Support\ChangeApprovals;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    $this->telco = Telco::factory()->create();
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->staff = User::factory()->forTelco($this->telco)->create();
    $this->agent = User::factory()->create();
    $this->boss = User::factory()->role(Role::Supervisor)->create();
    $this->ticket = Ticket::factory()->for($this->telco)->create(['requester_id' => $this->staff->id]);
    $this->approvals = app(ChangeApprovals::class);
    $this->pending = fn (array $with = []): ChangeRequest => ChangeRequest::factory()->create(['ticket_id' => $this->ticket->id, ...$with]);
});

it('asks the company\'s managers and waits for them', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->agent);

    livewire(StaffViewTicket::class, ['record' => $this->ticket->id])
        ->callAction('askApproval', ['title' => 'Upgrade RouterOS', 'risk' => 'high', 'plan' => 'Reboot at 2 AM', 'rollback_plan' => 'Restore backup'])
        ->assertHasNoActionErrors();

    expect($this->ticket->changeRequests()->sole()->status)->toBe(ChangeStatus::Pending)
        ->and($this->ticket->fresh()->status)->toBe(TicketStatus::WaitingTelco);
    Notification::assertSentTo($this->manager, CompanyNotice::class);
    Notification::assertNotSentTo($this->staff, CompanyNotice::class);
    expect(fn () => $this->approvals->ask($this->ticket->fresh(), ['title' => 'x', 'risk' => 'low', 'plan' => 'x', 'rollback_plan' => 'x'], $this->agent))->toThrow(ValidationException::class);
});

it('lets the manager approve in the portal, and books the time', function () {
    $change = ($this->pending)(['starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour()]);
    $this->ticket->update(['status' => TicketStatus::WaitingTelco]);
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->manager);

    livewire(ViewTicket::class, ['record' => $this->ticket->id])->assertSee($change->plan)->callAction('approve', ['note' => 'After midnight please'])->assertHasNoActionErrors();

    expect($change->fresh())->status->toBe(ChangeStatus::Approved)->decided_by_id->toBe($this->manager->id)
        ->and($this->ticket->fresh()->status)->toBe(TicketStatus::Open)
        ->and(MaintenanceWindow::sole())->telco_id->toBe($this->telco->id)->approved_by->toBe($this->manager->name);
});

it('shows ordinary company staff the plan, but not the buttons', function () {
    $change = ($this->pending)();
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->staff);

    livewire(ViewTicket::class, ['record' => $this->ticket->id])->assertSee($change->plan)->assertActionHidden('approve')->assertActionHidden('decline');
});

it('refuses an answer from anyone but that company\'s manager', function (User $who) {
    $change = ($this->pending)();

    expect(fn () => $this->approvals->decide($change, true, null, $who))->toThrow(AuthorizationException::class)
        ->and($change->fresh()->status)->toBe(ChangeStatus::Pending);
})->with([
    'their own staff' => fn () => $this->staff,
    'another company\'s manager' => fn () => User::factory()->forTelco(Telco::factory()->create(), Role::TelcoManager)->create(),
    'our agent' => fn () => $this->agent,
    'our supervisor, as if they were the manager' => fn () => $this->boss,
]);

it('will not approve twice, late, or on a closed ticket', function (array $change, array $ticket) {
    $pending = ($this->pending)($change);
    $this->ticket->update($ticket);

    expect(fn () => $this->approvals->decide($pending, true, null, $this->manager))->toThrow(Exception::class);
})->with([
    'already answered' => [['status' => 'rejected'], []],
    'time has passed' => [['starts_at' => '2020-01-01 00:00:00', 'ends_at' => '2020-01-01 01:00:00'], []],
    'closed' => [[], ['status' => 'closed']],
]);

it('lets a supervisor, but not an agent, record an answer given by phone', function () {
    $change = ($this->pending)();
    expect(fn () => $this->approvals->recordAnswer($change, true, 'Mr. Cruz', null, $this->agent))->toThrow(AuthorizationException::class);

    $this->approvals->recordAnswer($change, true, 'Mr. Cruz', 'By phone', $this->boss);

    expect($change->fresh())->status->toBe(ChangeStatus::Approved)->decided_by_name->toBe('Mr. Cruz')->decided_by_id->toBe($this->boss->id);
});
