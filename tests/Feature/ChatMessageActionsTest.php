<?php

use App\Enums\TicketSource;
use App\Events\TicketChanged;
use App\Livewire\TicketConversation;
use App\Models\Attachment;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Notifications\CompanyTicketUpdate;
use App\Notifications\TicketAlert;
use App\Services\Tickets\TicketService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Notification::fake();
    Storage::fake('local');
    Filament::setCurrentPanel('admin');
    $this->service = app(TicketService::class);
    $this->agent = User::factory()->create(['name' => 'Ana Agent']);
    $this->colleague = User::factory()->create(['name' => 'Ben Agent']);
    $this->telco = Telco::factory()->create();
    $this->customer = User::factory()->forTelco($this->telco)->create(['name' => 'Juan Customer']);
    $this->coworker = User::factory()->forTelco($this->telco)->create(['name' => 'Maria Customer']);
    $this->ticket = Ticket::factory()->for($this->telco)->create([
        'assignee_id' => $this->agent->id,
        'requester_id' => $this->customer->id,
    ]);
    $this->chat = function (User $as) {
        $this->actingAs($as->fresh());

        return livewire(TicketConversation::class, ['record' => $this->ticket]);
    };
});

it('allows replying to a specific message and renders the quoted preview', function () {
    $original = $this->service->reply($this->ticket, $this->customer, 'anong auto enable?', false, TicketSource::Portal);

    ($this->chat)($this->agent)
        ->call('startReply', $original->id)
        ->assertSet('replyToId', $original->id)
        ->assertSee('Replying to Juan Customer')
        ->set('data.body', 'automatic na yan pag nag migrate na to olt-watch')
        ->call('send', false)
        ->assertSet('replyToId', null)
        ->assertSee('anong auto enable?')
        ->assertSee('automatic na yan pag nag migrate na to olt-watch');

    $reply = $this->ticket->messages()->latest('id')->first();
    expect($reply->reply_to_id)->toBe($original->id);
});

it('prevents replying to an internal note publicly or across tickets', function () {
    $note = $this->service->reply($this->ticket, $this->agent, 'Internal check', true, TicketSource::Staff);
    $otherTicket = Ticket::factory()->for($this->telco)->create();
    $otherMessage = $this->service->reply($otherTicket, $this->agent, 'Other ticket msg', false, TicketSource::Staff);

    expect(fn () => $this->service->reply($this->ticket, $this->agent, 'Public reply', false, TicketSource::Staff, replyToId: $note->id))
        ->toThrow(ValidationException::class);

    expect(fn () => $this->service->reply($this->ticket, $this->customer, 'Sneaky reply', false, TicketSource::Portal, replyToId: $note->id))
        ->toThrow(ValidationException::class);

    expect(fn () => $this->service->reply($this->ticket, $this->agent, 'Cross ticket', false, TicketSource::Staff, replyToId: $otherMessage->id))
        ->toThrow(ValidationException::class);

    // Replying to an internal note with another internal note works.
    $internalReply = $this->service->reply($this->ticket, $this->colleague, 'Copy that', true, TicketSource::Staff, replyToId: $note->id);
    expect($internalReply->reply_to_id)->toBe($note->id);
});

it('allows unsending own message, deletes its attachments, and redacts quotes', function () {
    Storage::disk('local')->put('ticket-attachments/test.txt', 'secret');
    $message = $this->service->reply($this->ticket, $this->agent, 'Wrong message', false, TicketSource::Staff, [
        'ticket-attachments/test.txt' => 'test.txt',
    ]);
    $reply = $this->service->reply($this->ticket, $this->customer, 'Wait what?', false, TicketSource::Portal, replyToId: $message->id);

    Event::fake([TicketChanged::class]);

    $chat = ($this->chat)($this->agent);
    $drawnBefore = $chat->get('drawn');

    $chat->callAction('unsend', arguments: ['message' => $message->id])
        ->assertSee('You unsent a message')
        ->assertDontSee('Wrong message')
        ->assertSee('Message unsent');

    expect($chat->get('drawn'))->not->toBe($drawnBefore);

    $message->refresh();
    expect($message->isUnsent())->toBeTrue()
        ->and($message->body)->toBe('')
        ->and($message->mentions)->toBeNull()
        ->and(Attachment::where('ticket_message_id', $message->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists('ticket-attachments/test.txt'))->toBeFalse();

    Event::assertDispatched(TicketChanged::class);

    // The other side sees the author's name and cannot see the original body.
    ($this->chat)($this->customer)
        ->assertSee('Ana Agent unsent a message')
        ->assertSee('Message unsent')
        ->assertDontSee('Wrong message');

    // Cannot reply to an already-unsent message.
    expect(fn () => $this->service->reply($this->ticket, $this->customer, 'Late reply', false, TicketSource::Portal, replyToId: $message->id))
        ->toThrow(ValidationException::class);
});

it('forbids unsending someone else\'s message', function () {
    $message = $this->service->reply($this->ticket, $this->agent, 'Keep this', false, TicketSource::Staff);

    expect(fn () => $this->service->unsend($message, $this->colleague))
        ->toThrow(AuthorizationException::class);

    expect(fn () => $this->service->unsend($message, $this->customer))
        ->toThrow(AuthorizationException::class);

    expect($message->fresh()->isUnsent())->toBeFalse();
});

it('tags staff in internal notes without leaking to company users', function () {
    $message = $this->service->reply(
        $this->ticket,
        $this->agent,
        'Hey @Ben Agent please check, ignore @Juan Customer',
        true,
        TicketSource::Staff,
    );

    expect($message->mentions)->toBe([$this->colleague->id]);

    Notification::assertSentTo($this->colleague, TicketAlert::class, fn (TicketAlert $n) => $n->what === 'mentioned');
    Notification::assertNotSentTo($this->customer, CompanyTicketUpdate::class);

    ($this->chat)($this->colleague)
        ->assertSeeHtml('<span class="wt-mention wt-mention-me">@Ben Agent</span>');

    ($this->chat)($this->agent)
        ->assertSeeHtml('<span class="wt-mention">@Ben Agent</span>');
});

it('tags staff and company users in public replies and notifies them once', function () {
    $this->service->reply(
        $this->ticket,
        $this->agent,
        'Hi @Maria Customer and @Ben Agent, please check this.',
        false,
        TicketSource::Staff,
    );

    $saved = TicketMessage::latest('id')->first();
    expect($saved->mentions)->toEqualCanonicalizing([$this->coworker->id, $this->colleague->id]);

    Notification::assertSentTo($this->colleague, TicketAlert::class, fn (TicketAlert $n) => $n->what === 'mentioned');
    Notification::assertSentTo($this->coworker, CompanyTicketUpdate::class, fn (CompanyTicketUpdate $n) => $n->what === 'mentioned');
    Notification::assertSentTo($this->customer, CompanyTicketUpdate::class, fn (CompanyTicketUpdate $n) => $n->what === 'replied');
});

it('scopes mentionables for company users to their own company and participating staff', function () {
    $otherTelco = Telco::factory()->create();
    $stranger = User::factory()->forTelco($otherTelco)->create(['name' => 'Stranger User']);
    $uninvolvedStaff = User::factory()->create(['name' => 'Uninvolved Staff']);

    $chat = ($this->chat)($this->customer);
    $names = array_column($chat->viewData('mentionables'), 'name');

    expect($names)->toContain('Maria Customer', 'Ana Agent')
        ->not->toContain('Juan Customer', 'Stranger User', 'Uninvolved Staff');

    // Tagging a colleague notifies them with a mention update.
    $this->service->reply($this->ticket, $this->customer, 'Looping in @Maria Customer and @Ana Agent', false, TicketSource::Portal);

    Notification::assertSentTo($this->coworker, CompanyTicketUpdate::class, fn (CompanyTicketUpdate $n) => $n->what === 'mentioned');
    Notification::assertSentTo($this->agent, TicketAlert::class, fn (TicketAlert $n) => $n->what === 'mentioned');
    Notification::assertNotSentTo($stranger, CompanyTicketUpdate::class);
    Notification::assertNotSentTo($uninvolvedStaff, TicketAlert::class);
});
