<?php

use App\Enums\Role;
use App\Filament\Auth\StaffProfile;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\MonitoringDown;
use App\Notifications\StaffAlert;
use App\Notifications\TicketAlert;
use Filament\Facades\Filament;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['support.ticket_emails' => true, 'support.urgent_emails' => true]);
    Filament::setCurrentPanel('admin');
    $this->agent = User::factory()->role(Role::Agent)->create();
    $this->ticket = Ticket::factory()->for(Telco::factory())->create();
    $this->emailed = fn ($notification): bool => in_array('mail', $notification->via($this->agent->fresh()), true);
});

it('emails everything until someone turns a kind off', function () {
    expect(($this->emailed)(new TicketAlert($this->ticket, 'created')))->toBeTrue()
        ->and(($this->emailed)(new TicketAlert($this->ticket, 'assigned')))->toBeTrue()
        ->and(($this->emailed)(new StaffAlert('Fix time missed', 'x', urgent: true)))->toBeTrue()
        ->and(($this->emailed)(new MonitoringDown($this->ticket->telco, 'timeout')))->toBeTrue();
});

it('lets each person choose which emails they get', function () {
    $this->actingAs($this->agent);

    livewire(StaffProfile::class)->assertFormSet(['emails' => array_keys(User::EMAIL_KINDS)])
        ->fillForm(['emails' => ['assigned']])->call('save')->assertHasNoFormErrors();

    expect($this->agent->fresh()->muted_emails)->toBe(['new_ticket', 'urgent'])
        ->and(($this->emailed)(new TicketAlert($this->ticket, 'created')))->toBeFalse()
        ->and(($this->emailed)(new TicketAlert($this->ticket, 'assigned')))->toBeTrue()
        ->and(($this->emailed)(new StaffAlert('Fix time missed', 'x', urgent: true)))->toBeFalse()
        ->and(($this->emailed)(new MonitoringDown($this->ticket->telco, 'timeout')))->toBeFalse();

    // The bell still gets them.
    expect((new TicketAlert($this->ticket, 'created'))->via($this->agent->fresh()))->toContain('database');
    livewire(StaffProfile::class)->assertFormSet(['emails' => ['assigned']]);
});

it('does not ask staff for an authenticator unless an admin requires it', function () {
    $this->actingAs($this->agent)->get('/admin/tickets')->assertOk();

    config(['app.require_staff_mfa' => true]);
    $this->get('/admin/tickets')->assertRedirectContains('multi-factor-authentication');
});
