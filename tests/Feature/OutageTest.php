<?php

use App\Enums\OutageStatus;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\OutageResource\Pages\CreateOutage;
use App\Models\Outage;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Support\Outages;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->agent = User::factory()->create();
    $this->outages = app(Outages::class);
    [$this->one, $this->two] = [
        Ticket::factory()->for(Telco::factory()->create(['name' => 'Islanet', 'code' => 'ISL']))->create(),
        Ticket::factory()->for(Telco::factory()->create(['name' => 'Bayline', 'code' => 'BAY']))->create(),
    ];
    $this->outage = Outage::factory()->create();
    $this->link = fn (Ticket ...$tickets) => collect($tickets)->each->update(['outage_id' => $this->outage->id]);
});

it('posts one update to every ticket', function () {
    $this->actingAs($this->agent);

    livewire(CreateOutage::class)->fillForm(['title' => 'Upstream', 'ticket_ids' => [$this->one->id, $this->two->id], 'body' => 'We are checking'])->call('create')->assertHasNoFormErrors();

    foreach ([$this->one, $this->two] as $ticket) {
        expect($ticket->messages()->sole())->body->toBe('We are checking')->is_internal->toBeFalse();
    }
});

it('resolves every open ticket with it, and leaves finished ones alone', function () {
    ($this->link)($this->one, $this->two);
    $this->two->update(['status' => TicketStatus::Closed]);

    $this->outages->post($this->outage, OutageStatus::Resolved, 'Fixed', $this->agent);

    expect($this->one->fresh()->status)->toBe(TicketStatus::Resolved)
        ->and($this->two->fresh()->status)->toBe(TicketStatus::Closed)
        ->and($this->two->messages()->count())->toBe(0)
        ->and($this->outage->fresh()->resolved_at)->not->toBeNull();
});

it('refuses to tell one company about another', function (string $body, bool $refused) {
    ($this->link)($this->one, $this->two);
    $post = fn () => $this->outages->post($this->outage, OutageStatus::Identified, $body, $this->agent);

    $refused ? expect($post)->toThrow(ValidationException::class) : $post();

    expect($this->two->messages()->count())->toBe($refused ? 0 : 1);
})->with([
    'name' => ['The islanet router failed', true],
    'code' => ['Down at BAY too', true],
    'part of a word' => ['A delay in the bayou', false],
]);

it('gives a ticket added later the latest update', function () {
    ($this->link)($this->one);
    $this->outages->post($this->outage, OutageStatus::Identified, 'Found it', $this->agent);

    $this->outages->addTickets($this->outage, [$this->two->id], $this->agent);

    expect($this->two->fresh())->outage_id->toBe($this->outage->id)
        ->and($this->two->messages()->sole()->body)->toBe('Found it')
        ->and($this->one->messages()->count())->toBe(1);
});

it('will not add another company when the latest update names the first', function () {
    ($this->link)($this->one);
    $this->outages->post($this->outage, OutageStatus::Identified, 'Islanet core is down', $this->agent);

    expect(fn () => $this->outages->addTickets($this->outage, [$this->two->id], $this->agent))->toThrow(ValidationException::class)
        ->and($this->two->fresh()->outage_id)->toBeNull();
});

it('is for our staff only', function () {
    $client = User::factory()->forTelco($this->one->telco)->create();

    expect(fn () => $this->outages->post($this->outage, OutageStatus::Resolved, 'x', $client))->toThrow(AuthorizationException::class);
});
