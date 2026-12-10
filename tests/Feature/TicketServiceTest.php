<?php

use App\Enums\CloseReason;
use App\Enums\Role;
use App\Enums\Severity;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\Team;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Notifications\Channels\TelegramChannel;
use App\Notifications\TicketAlert;
use App\Services\Tickets\TicketService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    $this->service = app(TicketService::class);
    $this->telco = Telco::factory()->create();
    $this->client = User::factory()->forTelco($this->telco)->create();
    $this->agents = User::factory()->count(2)->create();
    $this->team = Team::create(['name' => 'MikroTik']);
    $this->team->users()->attach($this->agents);
    $this->issue = IssueType::create(['name' => 'Router', 'slug' => 'router', 'team_id' => $this->team->id, 'default_severity' => 's2']);
    $this->file = fn (array $extra = [], array $files = []) => $this->service->create(
        ['issue_type_id' => $this->issue->id, 'subject' => 'PPPoE down', 'description' => 'No sessions', ...$extra],
        TicketSource::Portal, $this->client, $files);
    $this->actingAs($this->client);
});

it('files a ticket for the right company and shares work across the team', function () {
    $first = ($this->file)();
    $second = ($this->file)(['telco_id' => Telco::factory()->create()->id]);

    expect($first->number)->toBe(sprintf('WT-%06d', $first->id))
        ->and($first->telco_id)->toBe($this->telco->id)
        ->and($second->telco_id)->toBe($this->telco->id)
        ->and($first->severity)->toBe(Severity::S2)
        ->and($first->requester_id)->toBe($this->client->id)
        ->and($first->assignee_id)->not->toBe($second->assignee_id)
        ->and([$first->assignee_id, $second->assignee_id])->each->toBeIn($this->agents->modelKeys());

    Notification::assertSentTo($first->assignee, TicketAlert::class);
    Notification::assertNotSentTo($this->client, TicketAlert::class);
});

it('counts other companies\' tickets when choosing the least busy person', function () {
    $other = Telco::factory()->create();
    Ticket::withoutEvents(fn () => Ticket::factory()->for($other)->count(3)->create(['assignee_id' => $this->agents[0]->id]));
    expect(Ticket::withoutGlobalScopes()->where('telco_id', $other->id)->count())->toBe(3);

    // The portal user cannot see those tickets, but the workload is still real.
    expect(($this->file)()->assignee_id)->toBe($this->agents[1]->id)
        ->and(($this->file)()->assignee_id)->toBe($this->agents[1]->id);
});

it('prefers the fixed person and skips anyone unavailable', function () {
    $this->issue->update(['default_assignee_id' => $this->agents[1]->id]);
    expect(($this->file)()->assignee_id)->toBe($this->agents[1]->id)
        ->and(($this->file)()->assignee_id)->toBe($this->agents[1]->id);

    $this->agents[1]->update(['is_available' => false]);
    expect(($this->file)()->assignee_id)->toBe($this->agents[0]->id);
});

it('gives the company\'s chosen person its new tickets while they are available', function () {
    $chosen = User::factory()->create();
    $this->telco->update(['default_assignee_id' => $chosen->id]);
    $this->issue->update(['default_assignee_id' => $this->agents[1]->id]);

    expect(($this->file)()->assignee_id)->toBe($chosen->id)
        ->and(($this->file)(['issue_type_id' => null])->assignee_id)->toBe($chosen->id);

    $chosen->update(['is_available' => false]);
    expect(($this->file)()->assignee_id)->toBe($this->agents[1]->id);

    // Nobody chosen and no issue rules: nobody.
    $this->telco->update(['default_assignee_id' => null]);
    expect(($this->file)(['issue_type_id' => null])->assignee_id)->toBeNull();
});

it('tells supervisors when nobody could be assigned', function () {
    $this->agents->each->update(['is_available' => false]);
    $supervisor = User::factory()->role(Role::Supervisor)->create();

    expect(($this->file)()->assignee_id)->toBeNull();
    Notification::assertSentTo($supervisor, TicketAlert::class);
});

it('refuses out of scope issues and other companies\' devices', function () {
    $fiber = IssueType::create(['name' => 'Fiber cut', 'slug' => 'fiber', 'in_scope' => false]);
    $device = Asset::withoutEvents(fn () => Asset::create(['telco_id' => Telco::factory()->create()->id, 'name' => 'Not yours']));

    expect(fn () => ($this->file)(['issue_type_id' => $fiber->id]))->toThrow(ValidationException::class)
        ->and(fn () => ($this->file)(['asset_id' => $device->id]))->toThrow(ValidationException::class)
        ->and(Ticket::count())->toBe(0);
});

it('keeps photos and refuses unsafe files', function () {
    Storage::put('ticket-attachments/proof.png', base64_decode(PNG));
    Storage::put('ticket-attachments/evil.png', '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>');
    Storage::put('secret.png', base64_decode(PNG));

    expect(($this->file)([], ['ticket-attachments/proof.png' => 'proof.png'])->attachments()->sole()->mime_type)->toBe('image/png')
        ->and(fn () => ($this->file)([], ['ticket-attachments/evil.png' => 'evil.png']))->toThrow(ValidationException::class)
        ->and(fn () => ($this->file)([], ['secret.png' => 'x.png']))->toThrow(ValidationException::class)
        ->and(fn () => ($this->file)([], ['ticket-attachments/../secret.png' => 'x.png']))->toThrow(ValidationException::class);
});

it('serves photos only to people allowed to see them', function () {
    Storage::put('ticket-attachments/proof.png', base64_decode(PNG));
    $url = route('attachments.show', ($this->file)([], ['ticket-attachments/proof.png' => 'proof.png'])->attachments()->sole());

    $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->agents[0])->get($url)->assertOk();
    $this->actingAs(User::factory()->forTelco(Telco::factory()->create())->create())->get($url)->assertNotFound();
    auth()->logout();
    $this->get($url)->assertRedirect('/portal/login');
});

it('moves status along as people reply', function () {
    $ticket = ($this->file)();
    $agent = $ticket->assignee;

    $this->actingAs($agent);
    $this->service->reply($ticket, $agent, 'checking', true, TicketSource::Staff);
    expect($ticket->first_responded_at)->toBeNull()->and($ticket->status)->toBe(TicketStatus::New);

    $this->service->reply($ticket, $agent, 'On it', false, TicketSource::Staff);
    expect($ticket->first_responded_at)->not->toBeNull()->and($ticket->status)->toBe(TicketStatus::Open);

    $this->service->changeStatus($ticket, TicketStatus::WaitingTelco, $agent);
    $this->actingAs($this->client);
    $note = $this->service->reply($ticket, $this->client, 'Here you go', true, TicketSource::Portal);
    expect($note->is_internal)->toBeFalse()->and($ticket->status)->toBe(TicketStatus::Open);
});

it('reopens a recently closed ticket but follows up on an old one', function () {
    $ticket = ($this->file)();
    $this->service->changeStatus($ticket, TicketStatus::Closed, null);

    $this->travel(6)->days();
    expect($this->service->reply($ticket, $this->client, 'Back again', false, TicketSource::Portal)->ticket_id)->toBe($ticket->id)
        ->and($ticket->status)->toBe(TicketStatus::Open)->and($ticket->closed_at)->toBeNull();

    $this->service->changeStatus($ticket, TicketStatus::Closed, null);
    $this->travel(8)->days();
    $followUp = $this->service->reply($ticket, $this->client, 'Again', false, TicketSource::Portal)->ticket;
    expect($followUp->id)->not->toBe($ticket->id)
        ->and($followUp->follow_up_to_id)->toBe($ticket->id)
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Closed);
});

it('closes resolved tickets after three days', function () {
    $ticket = ($this->file)();
    $this->service->changeStatus($ticket, TicketStatus::Resolved, null);

    $this->travel(2)->days();
    $this->artisan('tickets:auto-close');
    expect($ticket->fresh()->status)->toBe(TicketStatus::Resolved);

    $this->travel(2)->days();
    $this->artisan('tickets:auto-close');
    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed);
});

it('merges duplicates without exposing internal notes or crossing companies', function () {
    [$one, $two] = [($this->file)(), ($this->file)(['subject' => 'Same thing'])];
    $agent = $this->agents[0];
    $this->actingAs($agent);
    $secret = $this->service->reply($one, $agent, 'secret', true, TicketSource::Staff);
    $foreign = Ticket::factory()->create();

    expect(fn () => $this->service->merge($one, $foreign, $agent))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->merge($one, $one, $agent))->toThrow(ValidationException::class)
        ->and(fn () => $this->service->merge($one, $two, $this->client))->toThrow(AuthorizationException::class);

    $this->service->merge($one, $two, $agent);
    expect($one->fresh())->status->toBe(TicketStatus::Closed)->close_reason->toBe(CloseReason::Duplicate)
        ->and($secret->fresh())->ticket_id->toBe($two->id)->is_internal->toBeTrue()
        ->and(fn () => $this->service->reply($one->fresh(), $agent, 'x', false, TicketSource::Staff))->toThrow(ValidationException::class);

    $this->actingAs($this->client);
    expect(TicketMessage::where('ticket_id', $two->id)->pluck('body')->implode(' '))
        ->toContain('Merged from')->not->toContain('secret');
});

it('stops one company touching another\'s ticket', function () {
    $foreign = Ticket::withoutEvents(fn () => Ticket::factory()->create());

    expect(fn () => $this->service->reply($foreign, $this->client, 'hi', false, TicketSource::Portal))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->service->changeStatus($foreign, TicketStatus::Closed, $this->client))->toThrow(AuthorizationException::class)
        ->and(fn () => $foreign->update(['subject' => 'mine now']))->toThrow(AuthorizationException::class);
});

it('suggests similar open tickets from the same company only', function () {
    $mine = ($this->file)();
    $done = ($this->file)();
    $this->service->changeStatus($done, TicketStatus::Closed, null);
    $this->actingAs($this->agents[0]);
    Ticket::factory()->create(['subject' => 'PPPoE down']);

    expect($this->service->similar($this->telco->id, null, null, 'pppoe problem')->modelKeys())->toBe([$mine->id])
        ->and($this->service->similar($this->telco->id, null, null, '')->all())->toBe([]);
});

it('sends Telegram alerts only when set up, and never leaks the token', function () {
    $ticket = ($this->file)();
    $agent = $ticket->assignee;
    $alert = new TicketAlert($ticket, 'assigned');
    expect($alert->via($agent))->toBe(['database', 'mail'])->and((string) $alert->toMail($agent)->render())->toContain($ticket->number)
        ->and((new TicketAlert($ticket, 'replied'))->via($agent))->toBe(['database']);

    config(['services.telegram.bot_token' => 'TOPSECRET']);
    $agent->update(['telegram_chat_id' => '42']);
    expect($alert->via($agent))->toContain(TelegramChannel::class)
        ->and($alert->toDatabase($agent)['title'])->toContain($ticket->number);

    Http::fakeSequence()->push(['ok' => true])->push([], 403);
    (new TelegramChannel)->send($agent, $alert);
    Http::assertSent(fn (Request $r) => $r['chat_id'] === '42' && str_contains($r['text'], $ticket->number));

    try {
        (new TelegramChannel)->send($agent, $alert);
        $this->fail('Expected an error');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('403')->not->toContain('TOPSECRET');
    }
});
