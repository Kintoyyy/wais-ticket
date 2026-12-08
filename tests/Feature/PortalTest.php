<?php

use App\Enums\NoteCategory;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Portal\Resources\PersonResource\Pages as PersonPages;
use App\Filament\Portal\Resources\TicketResource\Pages as TicketPages;
use App\Livewire\TicketConversation;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\Telco;
use App\Models\TelcoNote;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    Filament::setCurrentPanel('portal');
    [$this->telco, $this->other] = Telco::factory()->count(2)->create()->all();
    $this->user = User::factory()->forTelco($this->telco)->create();
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->outsider = User::factory()->forTelco($this->other)->create();
    $this->agent = User::factory()->create();
    $this->issue = IssueType::create(['name' => 'MikroTik', 'slug' => 'mikrotik']);
    $this->fiber = IssueType::create(['name' => 'Fiber cut', 'slug' => 'physical', 'in_scope' => false, 'out_of_scope_message' => 'Call your field team']);
    $this->ticket = Ticket::factory()->for($this->telco)->create(['subject' => 'Hotspot login broken']);
    $this->foreign = Ticket::factory()->for($this->other)->create(['subject' => 'SECRET OTHER COMPANY']);
    $this->actingAs($this->user);
});

it('opens every page', function (string $path) {
    $this->actingAs($this->manager)->get('/portal'.str_replace('{ticket}', (string) $this->ticket->id, $path))->assertOk();
})->with(['/tickets', '/tickets/create', '/tickets/{ticket}', '/notes', '/reports', '/staff', '/staff/create', '/profile']);

it('sends people to sign in, and keeps out staff and anyone switched off', function () {
    $this->actingAs($this->agent)->get('/portal/tickets')->assertForbidden();
    $this->user->forceFill(['is_active' => false])->save();
    $this->actingAs($this->user)->get('/portal/tickets')->assertForbidden();
    $this->telco->update(['is_active' => false]);
    $this->actingAs($this->manager->fresh())->get('/portal/tickets')->assertForbidden();
    auth()->logout();
    $this->get('/portal/tickets')->assertRedirect('/portal/login');
});

it('never shows another company\'s tickets', function () {
    $this->get('/portal/tickets')->assertSee('Hotspot login broken')->assertDontSee('SECRET OTHER COMPANY');
    $this->get("/portal/tickets/{$this->foreign->id}")->assertNotFound();
    livewire(TicketPages\ListTickets::class)->searchTable('SECRET')->assertCanNotSeeTableRecords([$this->foreign]);
});

it('shows replies but never internal notes', function () {
    $service = app(TicketService::class);
    $service->reply($this->ticket, $this->agent, 'VISIBLE REPLY', false, TicketSource::Staff);
    $service->reply($this->ticket, $this->agent, 'HIDDEN NOTE', true, TicketSource::Staff);

    $this->get("/portal/tickets/{$this->ticket->id}")->assertSee('VISIBLE REPLY')->assertDontSee('HIDDEN NOTE')->assertDontSee('Save as internal note');
});

it('reports a problem with a photo', function () {
    $file = UploadedFile::fake()->createWithContent('proof.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    livewire(TicketPages\CreateTicket::class)
        ->fillForm(['issue_type_id' => $this->issue->id])
        ->fillForm(['severity' => 's1', 'subject' => 'All down', 'description' => 'Since 9 AM', 'attachments' => [$file]])
        ->call('create')->assertHasNoFormErrors();

    $ticket = Ticket::latest('id')->first();
    expect($ticket)->telco_id->toBe($this->telco->id)->requester_id->toBe($this->user->id)->severity->value->toBe('s1')
        ->and($ticket->attachments()->sole())->name->toBe('proof.png')->mime_type->toBe('image/png');
    $this->get(route('attachments.show', $ticket->attachments()->sole()))->assertOk();
    $this->actingAs($this->outsider)->get(route('attachments.show', $ticket->attachments()->withoutGlobalScopes()->sole()))->assertNotFound();
});

it('explains out of scope problems instead of opening a ticket', function () {
    $before = Ticket::count();
    livewire(TicketPages\CreateTicket::class)
        ->fillForm(['issue_type_id' => $this->fiber->id])
        ->assertSee('Call your field team')
        ->call('create');

    expect(Ticket::count())->toBe($before);
});

it('warns about similar tickets from the same company', function () {
    livewire(TicketPages\CreateTicket::class)
        ->fillForm(['issue_type_id' => $this->issue->id])
        ->fillForm(['subject' => 'hotspot not working SECRET'])
        ->assertSee('Is it one of these?')->assertSee('Hotspot login broken')->assertDontSee('SECRET OTHER COMPANY');
});

it('replies and marks a ticket fixed', function () {
    livewire(TicketConversation::class, ['record' => $this->ticket])->fillForm(['body' => 'More info'])->call('send', true);
    expect($this->ticket->messages()->sole()->is_internal)->toBeFalse();

    livewire(TicketPages\ViewTicket::class, ['record' => $this->ticket->id])->callAction('fixed');
    expect($this->ticket->fresh()->status)->toBe(TicketStatus::Resolved);
});

it('shows only notes shared with the company', function () {
    foreach ([[$this->telco, true, 'SHARED'], [$this->telco, false, 'PRIVATE'], [$this->other, true, 'FOREIGN']] as [$telco, $shared, $title]) {
        TelcoNote::withoutEvents(fn () => TelcoNote::create(['telco_id' => $telco->id, 'category' => NoteCategory::Quirk, 'title' => $title, 'body' => 'x', 'is_shared' => $shared]));
    }
    $this->get('/portal/notes')->assertSee('SHARED')->assertDontSee('PRIVATE')->assertDontSee('FOREIGN');
});

it('lets only managers manage staff, and only their own', function () {
    $this->get('/portal/staff')->assertForbidden();

    $this->actingAs($this->manager);
    $this->get("/portal/staff/{$this->user->id}/edit")->assertOk();
    $this->get("/portal/staff/{$this->outsider->id}/edit")->assertNotFound();
    $this->get("/portal/staff/{$this->agent->id}/edit")->assertNotFound();
    livewire(PersonPages\ListPeople::class)->assertCanSeeTableRecords([$this->user])->assertCanNotSeeTableRecords([$this->outsider, $this->agent]);
});

it('adds staff to the manager\'s own company, never as our staff', function () {
    $this->actingAs($this->manager);
    livewire(PersonPages\CreatePerson::class)
        ->fillForm(['name' => 'New', 'email' => 'new@example.com', 'role' => 'telco_user'])->call('create')->assertHasNoFormErrors();
    $new = User::firstWhere('email', 'new@example.com');
    expect($new)->telco_id->toBe($this->telco->id)->role->toBe(Role::TelcoUser);

    livewire(PersonPages\CreatePerson::class)
        ->fillForm(['name' => 'Evil', 'email' => 'evil@example.com'])->set('data.role', 'admin')->call('create');
    expect(User::firstWhere('email', 'evil@example.com'))->toBeNull();
});

it('works as a phone app', function () {
    $this->get('/portal/tickets')->assertSee('manifest.webmanifest', false);
    expect(json_decode(file_get_contents(public_path('manifest.webmanifest')), true))->start_url->toBe('/portal');
    expect(getimagesize(public_path('icons/icon-512.png'))[0])->toBe(512);
});

it('offers Send only for problems we handle, and never asks for the device twice', function () {
    $this->issue->update(['questions' => [['key' => 'router', 'label' => 'Which router?', 'type' => 'text', 'required' => true, 'device' => true]]]);
    $device = Asset::create(['telco_id' => $this->telco->id, 'name' => 'core']);

    livewire(TicketPages\CreateTicket::class)->assertDontSeeText('Send')
        ->fillForm(['issue_type_id' => $this->fiber->id])->assertDontSeeText('Send')
        ->fillForm(['issue_type_id' => $this->issue->id])->assertSeeText('Send')->assertSee('Which router?')
        ->fillForm(['asset_id' => $device->id, 'severity' => 's3', 'subject' => 'x', 'description' => 'y'])->assertDontSee('Which router?')
        ->call('create')->assertHasNoFormErrors();

    expect(Ticket::latest('id')->first()->asset_id)->toBe($device->id);
});

it('uses wording that makes sense to the company', function () {
    $this->ticket->update(['status' => TicketStatus::WaitingTelco]);
    $this->get("/portal/tickets/{$this->ticket->id}")->assertSee('Needs your reply')->assertDontSee('Waiting on telco');
});

it('finds tickets by number', function () {
    livewire(TicketPages\ListTickets::class)->searchTable($this->ticket->number)->assertCanSeeTableRecords([$this->ticket]);
    livewire(TicketPages\ListTickets::class)->searchTable($this->foreign->number)->assertCanNotSeeTableRecords([$this->foreign]);
});
