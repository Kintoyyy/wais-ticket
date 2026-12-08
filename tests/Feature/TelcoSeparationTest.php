<?php

use App\Enums\NoteCategory;
use App\Enums\Role;
use App\Models\Attachment;
use App\Models\Telco;
use App\Models\TelcoNote;
use App\Models\Ticket;
use App\Models\TicketEvent;
use App\Models\TicketMessage;
use App\Models\User;

beforeEach(function () {
    [$this->a, $this->b] = Telco::factory()->count(2)->create()->all();
    $this->userA = User::factory()->forTelco($this->a)->create();
    $this->ticketA = Ticket::factory()->for($this->a)->create();
    $this->ticketB = Ticket::factory()->for($this->b)->create();
});

function attachTo(Ticket $ticket, ?TicketMessage $message = null): Attachment
{
    return Attachment::create(['ticket_id' => $ticket->id, 'ticket_message_id' => $message?->id,
        'path' => 'x.png', 'name' => 'x.png', 'mime_type' => 'image/png', 'size' => 1]);
}

function messageOn(Ticket $ticket, bool $internal): TicketMessage
{
    return TicketMessage::create(['ticket_id' => $ticket->id, 'body' => 'hi', 'is_internal' => $internal, 'channel' => 'portal']);
}

it('shows a telco user only their own company and tickets', function () {
    $this->actingAs($this->userA);

    expect(Ticket::pluck('id')->all())->toBe([$this->ticketA->id])
        ->and(Ticket::find($this->ticketB->id))->toBeNull()
        ->and(Telco::pluck('id')->all())->toBe([$this->a->id])
        ->and($this->userA->can('view', $this->ticketB))->toBeFalse()
        ->and($this->userA->can('view', $this->ticketA))->toBeTrue();
});

it('shows our staff every company', function () {
    $this->actingAs(User::factory()->create());

    expect(Ticket::count())->toBe(2)->and(Telco::count())->toBe(2);
});

it('forces a telco user\'s new ticket into their own company', function () {
    $this->actingAs($this->userA);

    expect(Ticket::factory()->make(['telco_id' => $this->b->id])->save())->toBeTrue()
        ->and(Ticket::withoutGlobalScopes()->where('telco_id', $this->b->id)->count())->toBe(1);
});

it('hides internal notes, their files and internal history from telcos', function () {
    $public = messageOn($this->ticketA, false);
    $internal = messageOn($this->ticketA, true);
    $visible = [attachTo($this->ticketA), attachTo($this->ticketA, $public)];
    $hidden = [attachTo($this->ticketA, $internal), attachTo($this->ticketB), attachTo($this->ticketB, messageOn($this->ticketB, false))];
    TicketEvent::create(['ticket_id' => $this->ticketA->id, 'type' => 'assigned']);
    TicketEvent::create(['ticket_id' => $this->ticketB->id, 'type' => 'created']);

    $this->actingAs($this->userA);

    expect(TicketMessage::pluck('id')->all())->toBe([$public->id])
        ->and(Attachment::pluck('id')->all())->toBe(array_map(fn ($a) => $a->id, $visible))
        ->and(TicketEvent::count())->toBe(0);

    foreach ($visible as $file) {
        expect($this->userA->can('view', $file))->toBeTrue();
    }
    foreach ($hidden as $file) {
        expect($this->userA->can('view', $file))->toBeFalse();
    }
});

it('limits notes to shared ones for telcos and commercial ones to supervisors', function () {
    $note = fn (Telco $t, NoteCategory $c, bool $shared) => TelcoNote::create(
        ['telco_id' => $t->id, 'category' => $c, 'title' => 'n', 'body' => 'b', 'is_shared' => $shared]);
    $shared = $note($this->a, NoteCategory::Procedure, true);
    $note($this->a, NoteCategory::Quirk, false);
    $note($this->a, NoteCategory::Commercial, true);
    $note($this->b, NoteCategory::Procedure, true);

    $this->actingAs($this->userA);
    expect(TelcoNote::pluck('id')->all())->toBe([$shared->id]);

    $this->actingAs(User::factory()->create());
    expect(TelcoNote::count())->toBe(3);

    $this->actingAs(User::factory()->role(Role::Supervisor)->create());
    expect(TelcoNote::count())->toBe(4);
});

it('lets a company manager manage only their own staff', function () {
    $manager = User::factory()->forTelco($this->a, Role::TelcoManager)->create();
    $userB = User::factory()->forTelco($this->b)->create();
    $agent = User::factory()->create();

    expect($manager->can('update', $this->userA))->toBeTrue()
        ->and($manager->can('update', $userB))->toBeFalse()
        ->and($manager->can('update', $agent))->toBeFalse()
        ->and($this->userA->can('viewAny', User::class))->toBeFalse();
});

it('never mass assigns role or company', function () {
    $this->userA->fill(['role' => 'admin', 'telco_id' => null, 'name' => 'New name']);

    expect($this->userA->role)->toBe(Role::TelcoUser)
        ->and($this->userA->telco_id)->toBe($this->a->id)
        ->and($this->userA->name)->toBe('New name');
});
