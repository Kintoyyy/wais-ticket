<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\TicketResource\Pages\ListTickets;
use App\Filament\Admin\Resources\TicketResource\Pages\ViewTicket;
use App\Models\AiNote;
use App\Models\Attachment;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->disk = Storage::fake(TicketService::ATTACHMENT_DISK);
    $this->admin = User::factory()->role(Role::Admin)->create(['password' => 'right-password']);
    $this->ticket = Ticket::factory()->for(Telco::factory())->create();
});

it('deletes a ticket with its files once the admin gives their password', function () {
    $this->disk->put('attachments/log.txt', 'x');
    Attachment::create(['ticket_id' => $this->ticket->id, 'path' => 'attachments/log.txt', 'name' => 'log.txt', 'mime_type' => 'text/plain', 'size' => 1]);
    AiNote::create(['subject_type' => $this->ticket->getMorphClass(), 'subject_id' => $this->ticket->id, 'state' => 'done']);
    $this->ticket->events()->create(['type' => 'created']);
    $this->actingAs($this->admin);

    livewire(ViewTicket::class, ['record' => $this->ticket->id])
        ->callAction('delete', ['password' => 'wrong'])->assertHasActionErrors(['password' => 'current_password']);
    expect(Ticket::find($this->ticket->id))->not->toBeNull();

    livewire(ViewTicket::class, ['record' => $this->ticket->id])
        ->callAction('delete', ['password' => 'right-password'])->assertHasNoActionErrors()->assertRedirect();

    expect(Ticket::find($this->ticket->id))->toBeNull()
        ->and(Attachment::withoutGlobalScopes()->count())->toBe(0)
        ->and(AiNote::count())->toBe(0);
    $this->disk->assertMissing('attachments/log.txt');
});

it('deletes several selected tickets at once', function () {
    $other = Ticket::factory()->for(Telco::factory())->create();
    $kept = Ticket::factory()->for(Telco::factory())->create();
    $this->actingAs($this->admin);

    livewire(ListTickets::class)
        ->selectTableRecords([$this->ticket->id, $other->id])
        ->callAction(TestAction::make('delete')->table()->bulk(), ['password' => 'right-password'])
        ->assertHasNoActionErrors();

    expect(Ticket::pluck('id')->all())->toBe([$kept->id]);
});

it('lets only admins delete tickets', function (Role $role) {
    $this->actingAs(User::factory()->role($role)->create(['password' => 'right-password']));

    livewire(ViewTicket::class, ['record' => $this->ticket->id])->assertActionHidden('delete');
    livewire(ListTickets::class)->assertActionHidden(TestAction::make('delete')->table()->bulk());
    expect(fn () => app(TicketService::class)->delete($this->ticket, auth()->user()))->toThrow(AuthorizationException::class)
        ->and(Ticket::find($this->ticket->id))->not->toBeNull();
})->with([Role::Supervisor, Role::Agent]);
