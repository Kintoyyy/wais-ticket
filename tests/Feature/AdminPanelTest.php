<?php

use App\Enums\CloseReason;
use App\Enums\NoteCategory;
use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\OnCallShiftResource;
use App\Filament\Admin\Resources\SlaTargetResource\Pages\ManageSlaTargets;
use App\Filament\Admin\Resources\TelcoResource;
use App\Filament\Admin\Resources\TelcoResource\Pages\EditTelco;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers as RM;
use App\Filament\Admin\Resources\TicketResource;
use App\Filament\Admin\Resources\TicketResource\Pages as TicketPages;
use App\Filament\Admin\Resources\UserResource\Pages as UserPages;
use App\Livewire\TicketConversation;
use App\Models\Asset;
use App\Models\IssueType;
use App\Models\LibrenmsConnection;
use App\Models\MonthlyReport;
use App\Models\OnCallShift;
use App\Models\Outage;
use App\Models\SlaTarget;
use App\Models\Telco;
use App\Models\TelcoNote;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Database\Seeders\BaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Notification::fake();
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->agent = User::factory()->create();
    $this->telco = Telco::factory()->create();
    $this->issue = IssueType::create(['name' => 'MikroTik', 'slug' => 'mikrotik',
        'questions' => [['key' => 'model', 'label' => 'Which router?', 'type' => 'text', 'required' => true]]]);
    $this->ticket = Ticket::factory()->for($this->telco)->create(['subject' => 'Router rebooting']);
    $this->actingAs($this->admin);
});

it('opens every page', function (string $path) {
    $this->get('/admin'.strtr($path, ['{company}' => $this->telco->id, '{issue}' => $this->issue->id, '{ticket}' => $this->ticket->id]))->assertOk();
})->with(['', '/tickets', '/tickets/create', '/companies', '/companies/create', '/companies/{company}', '/companies/{company}/edit', '/alerts',
    '/shift-handover', '/settings/issue-types', '/settings/issue-types/create', '/settings/issue-types/{issue}/edit', '/settings/teams', '/settings/teams/create', '/settings/canned-replies', '/settings/canned-replies/create', '/people', '/people/create', '/tickets/{ticket}', '/profile']);

it('keeps telco users out of the staff panel', function () {
    $this->actingAs(User::factory()->forTelco($this->telco, Role::TelcoManager)->create());
    $this->get('/admin/tickets')->assertForbidden();
});

it('keeps settings away from agents', function () {
    $this->actingAs($this->agent);
    $this->get('/admin/people')->assertForbidden();
    $this->get('/admin/settings/issue-types/create')->assertForbidden();
    $this->get('/admin/companies/create')->assertForbidden();
    $this->get(TelcoResource::getUrl('edit', ['record' => $this->telco]))->assertForbidden();
});

it('logs a ticket from a phone call, asking that issue\'s questions', function () {
    livewire(TicketPages\CreateTicket::class)
        ->fillForm(['source' => 'phone', 'telco_id' => $this->telco->id, 'issue_type_id' => $this->issue->id, 'subject' => 'Down', 'description' => 'It is down'])
        ->call('create')->assertHasFormErrors(['answers.model' => 'required'])
        ->fillForm(['answers.model' => 'CCR2116'])
        ->call('create')->assertHasNoFormErrors();

    expect(Ticket::latest('id')->first())->source->value->toBe('phone')->answers->toBe(['model' => 'CCR2116'])->telco_id->toBe($this->telco->id);
});

it('shows pinned warnings on the ticket until they expire', function () {
    $note = TelcoNote::create(['telco_id' => $this->telco->id, 'category' => NoteCategory::Quirk, 'title' => 'DO NOT REBOOT', 'body' => 'Ask first', 'is_pinned' => true]);
    $url = TicketResource::getUrl('view', ['record' => $this->ticket]);
    $this->get($url)->assertSee('DO NOT REBOOT');

    $note->update(['expires_at' => now()->subHour()]);
    $this->get($url)->assertDontSee('DO NOT REBOOT');
});

it('replies and saves internal notes', function () {
    livewire(TicketConversation::class, ['record' => $this->ticket])
        ->call('send', false)->assertHasFormErrors(['body' => 'required_without'])
        ->fillForm(['body' => 'Public <b>hello</b>'])->call('send', false)->assertHasNoFormErrors()
        ->fillForm(['body' => 'Private'])->call('send', true)
        ->assertSee('Public <b>hello</b>')->assertSee('Internal note');

    expect(TicketMessage::orderBy('id')->pluck('is_internal')->all())->toBe([false, true])
        ->and($this->ticket->fresh()->status)->toBe(TicketStatus::Open);
});

it('assigns, changes status, edits and merges', function () {
    $other = Ticket::factory()->for($this->telco)->create();
    $page = livewire(TicketPages\ViewTicket::class, ['record' => $this->ticket->id]);

    $page->callAction('take')->assertDispatched('ticket-changed');
    $page->callAction('assign', ['assignee_id' => $this->agent->id]);
    expect($this->ticket->fresh()->assignee_id)->toBe($this->agent->id);

    $page->callAction('details', ['severity' => 's1', 'type' => 'incident', 'vendor_reference' => 'V-1'])->assertHasNoActionErrors();
    expect($this->ticket->fresh())->severity->value->toBe('s1')->vendor_reference->toBe('V-1');

    $page->callAction('status', ['status' => 'closed', 'close_reason' => 'out_of_scope'])->assertHasNoActionErrors();
    expect($this->ticket->fresh())->status->toBe(TicketStatus::Closed)->close_reason->toBe(CloseReason::OutOfScope);

    $page->callAction('merge', ['target_id' => $other->id])->assertHasNoActionErrors();
    expect($this->ticket->fresh()->merged_into_id)->toBe($other->id);
});

it('shows every profile tab', function (string $manager) {
    Asset::create(['telco_id' => $this->telco->id, 'name' => 'CCR', 'os' => 'routeros']);
    livewire($manager, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])->assertOk();
})->with([RM\NotesRelationManager::class, RM\ContactsRelationManager::class, RM\ContractsRelationManager::class,
    RM\MaintenanceWindowsRelationManager::class, RM\AssetsRelationManager::class, RM\TicketsRelationManager::class]);

it('adds a note owned by its author', function () {
    livewire(RM\NotesRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->callTableAction('create', data: ['title' => 'VPN', 'category' => 'access', 'body' => 'See vault'])->assertHasNoTableActionErrors();

    expect(TelcoNote::sole())->owner_id->toBe($this->admin->id)->telco_id->toBe($this->telco->id);
});

it('connects LibreNMS, and never sends a saved token to a new address', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake(['one.test/*' => Http::response(['status' => 'ok', 'alerts' => []]), 'evil.test/*' => Http::response(['status' => 'ok', 'alerts' => []])]);
    $limits = ['is_enabled' => true, 'allow_http' => false, 'hold_minutes' => 5, 'recovery_minutes' => 10, 'mass_outage_devices' => 10];
    $page = livewire(EditTelco::class, ['record' => $this->telco->id]);

    $page->callAction('librenms', ['base_url' => 'https://one.test', 'api_token' => 'SECRET', ...$limits])->assertHasNoActionErrors()->assertNotified('Connected to LibreNMS');
    $page->callAction('librenms', ['base_url' => 'https://evil.test', 'api_token' => '', ...$limits]);

    expect(LibrenmsConnection::sole())->base_url->toBe('https://one.test')->api_token->toBe('SECRET');
    Http::assertNotSent(fn ($r) => str_contains($r->url(), 'evil.test'));
    $this->get(TelcoResource::getUrl('view', ['record' => $this->telco]))->assertOk()->assertDontSee('SECRET');
    $this->get(TelcoResource::getUrl('edit', ['record' => $this->telco]))->assertOk()->assertDontSee('SECRET')->assertSee('https://one.test');

    // The company page links to it for everyone on our team.
    $this->actingAs($this->agent);
    livewire(ViewTelco::class, ['record' => $this->telco->id])->assertActionVisible('openLibrenms')->assertActionHasUrl('openLibrenms', 'https://one.test')
        ->assertActionHidden('openProxmox');
});

it('invites people with the right role and company', function () {
    livewire(UserPages\CreateUser::class)
        ->fillForm(['name' => 'Ana', 'email' => 'ana@example.com', 'role' => 'telco_manager'])
        ->call('create')->assertHasFormErrors(['telco_id' => 'required'])
        ->fillForm(['telco_id' => $this->telco->id])->call('create')->assertHasNoFormErrors();

    expect(User::firstWhere('email', 'ana@example.com'))->role->toBe(Role::TelcoManager)->telco_id->toBe($this->telco->id);
});

it('keeps messages sent in the same second in order', function () {
    $this->freezeTime();
    $service = app(TicketService::class);
    foreach ([['FIRST', true], ['SECOND', false], ['THIRD', true]] as [$body, $internal]) {
        $service->reply($this->ticket, $this->agent, $body, $internal, TicketSource::Staff);
    }

    livewire(TicketConversation::class, ['record' => $this->ticket])->assertSeeInOrder(['FIRST', 'SECOND', 'THIRD']);
});

it('opens every support page', function (string $page) {
    (new BaseSeeder)->run();
    $outage = Outage::factory()->create();
    MonthlyReport::factory()->create();

    $this->actingAs($this->admin)->get('/admin/'.str_replace('{outage}', (string) $outage->id, $page))->assertOk();
})->with(['outages', 'outages/create', 'outages/{outage}', 'email', 'reports', 'on-call', 'settings/response-targets', 'settings/holidays', 'settings/system-check', 'tickets?tab=late']);

it('repeats an on-call shift each week', function () {
    OnCallShiftResource::createShifts(['user_id' => $this->agent->id, 'starts_at' => '2026-12-07 12:00:00', 'ends_at' => '2026-12-07 22:00:00', 'weeks' => 3]);

    expect(OnCallShift::pluck('starts_at')->map->toDateTimeString()->all())->toBe(['2026-12-07 12:00:00', '2026-12-14 12:00:00', '2026-12-21 12:00:00']);
});

it('saves a response target given in hours', function () {
    $this->actingAs(User::factory()->role(Role::Supervisor)->create());

    livewire(ManageSlaTargets::class)
        ->callAction('create', ['severity' => 's1', 'response_hours' => 0.25, 'resolve_hours' => 4, 'business_hours' => false])->assertHasNoActionErrors()
        ->callAction('create', ['severity' => 's1', 'response_hours' => 1, 'resolve_hours' => 4, 'business_hours' => false])->assertHasActionErrors(['severity']);

    expect(SlaTarget::sole())->response_minutes->toBe(15)->resolve_minutes->toBe(240);
});
