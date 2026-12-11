<?php

use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketSource;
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

it('skips email for routine LibreNMS tickets but still emails S1 outages and assignments', function () {
    $s2 = Ticket::factory()->for($this->ticket->telco)->create([
        'source' => TicketSource::LibreNms,
        'severity' => Severity::S2,
        'subject' => 'comp-dsw2: Link Down',
    ]);
    $s1 = Ticket::factory()->for($this->ticket->telco)->create([
        'source' => TicketSource::LibreNms,
        'severity' => Severity::S1,
        'subject' => 'Possible outage: 5 devices down',
    ]);

    expect(($this->emailed)(new TicketAlert($s2, 'new')))->toBeFalse()
        ->and((new TicketAlert($s2, 'new'))->via($this->agent))->toContain('database')
        ->and(($this->emailed)(new TicketAlert($s2, 'assigned')))->toBeTrue()
        ->and(($this->emailed)(new TicketAlert($s1, 'new')))->toBeTrue();

    $mail = (new TicketAlert($s1, 'new'))->toMail($this->agent);
    $html = (string) $mail->render();
    expect($mail->subject)->toBe("[{$s1->number}] Possible outage: 5 devices down")
        ->and($html)->toContain('New ticket')
        ->and($html)->toContain($s1->telco->name)
        ->and($html)->toContain('S1 · Total outage')
        ->and($html)->toContain('LibreNMS')
        ->and($html)->toContain('Details');
});

it('avoids sending back-to-back emails to the same person for the same ticket', function () {
    $first = new TicketAlert($this->ticket, 'new');
    $second = new TicketAlert($this->ticket, 'assigned');
    $sla = new StaffAlert('Late: '.$this->ticket->number, 'x', urgent: true, ticketId: $this->ticket->id);

    expect($first->shouldSend($this->agent, 'mail'))->toBeTrue()
        ->and($second->shouldSend($this->agent, 'mail'))->toBeFalse()
        ->and($sla->shouldSend($this->agent, 'mail'))->toBeFalse()
        // Bell notifications are never suppressed by the email cooldown.
        ->and($second->shouldSend($this->agent, 'database'))->toBeTrue();

    $this->travel(31)->minutes();
    expect($sla->shouldSend($this->agent, 'mail'))->toBeTrue();
});
