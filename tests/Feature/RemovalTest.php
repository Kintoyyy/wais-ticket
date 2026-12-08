<?php

use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Admin\Resources\TelcoResource\Pages as TelcoPages;
use App\Filament\Admin\Resources\UserResource\Pages as UserPages;
use App\Filament\Portal\Resources\PersonResource\Pages as PersonPages;
use App\Jobs\SyncLibreNmsDevices;
use App\Models\LibrenmsConnection;
use App\Models\Retainer;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\TicketAlert;
use App\Services\Billing\Ledger;
use App\Services\Companies\CompanyArchive;
use App\Services\People\UserAccounts;
use App\Services\Tickets\TicketService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Notification::fake();
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->agent = User::factory()->create(['name' => 'Ana Agent', 'email' => 'ana@wais.test', 'phone' => '0917']);
    $this->telco = Telco::factory()->create();
    $this->staff = User::factory()->forTelco($this->telco)->create();
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->ticket = Ticket::factory()->for($this->telco)->create(['assignee_id' => $this->agent->id, 'status' => TicketStatus::Open]);
    $this->actingAs($this->admin);
});

it('deletes a person but keeps their name on what they did', function () {
    $message = $this->ticket->messages()->create(['user_id' => $this->agent->id, 'body' => 'Hi', 'is_internal' => false, 'channel' => 'staff']);

    livewire(UserPages\ListUsers::class)->callTableAction('deletePerson', $this->agent)->assertCanNotSeeTableRecords([$this->agent]);

    expect(User::find($this->agent->id))->toBeNull()
        ->and($message->fresh()->user->name)->toBe('Ana Agent')
        ->and($this->ticket->fresh()->assignee_id)->toBeNull()
        ->and(User::withTrashed()->find($this->agent->id))->is_active->toBeFalse()->phone->toBeNull()->email->not->toBe('ana@wais.test')
        ->and(auth()->guard('web')->validate(['email' => 'ana@wais.test', 'password' => 'password']))->toBeFalse();

    // Their address can be used again.
    User::factory()->create(['email' => 'ana@wais.test']);
});

it('alerts supervisors when a company replies to a ticket whose handler was deleted', function () {
    $this->ticket->update(['status' => TicketStatus::Resolved, 'resolved_at' => now()]);
    app(UserAccounts::class)->delete($this->agent, $this->admin);

    app(TicketService::class)->reply($this->ticket->fresh(), $this->staff, 'Down again', false, TicketSource::Portal);

    expect($this->ticket->fresh()->assignee_id)->toBeNull();
    Notification::assertSentTo($this->admin, TicketAlert::class);
});

it('limits who can delete whom', function () {
    $accounts = app(UserAccounts::class);
    $outsider = User::factory()->forTelco(Telco::factory()->create())->create();
    $tries = fn (User $person, User $actor) => fn () => $accounts->delete($person, $actor);

    expect($tries($this->admin, $this->admin))->toThrow(AuthorizationException::class)
        ->and($tries($this->staff, $this->agent))->toThrow(AuthorizationException::class)
        ->and($tries($outsider, $this->manager))->toThrow(AuthorizationException::class)
        ->and($tries($this->agent, $this->manager))->toThrow(AuthorizationException::class)
        ->and($tries(User::factory()->forTelco($this->telco, Role::TelcoManager)->create(), $this->manager))->toThrow(AuthorizationException::class);
});

it('lets a company manager delete their own staff', function () {
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->manager);

    livewire(PersonPages\EditPerson::class, ['record' => $this->staff->id])->callAction('deletePerson');

    expect(User::find($this->staff->id))->toBeNull();
});

it('archives a company, disables its people, and brings back only those who had access', function () {
    $left = User::factory()->forTelco($this->telco)->create();
    $left->forceFill(['is_active' => false])->save();

    livewire(TelcoPages\ViewTelco::class, ['record' => $this->telco->id])->callAction('archive');

    expect($this->staff->fresh()->is_active)->toBeFalse()
        ->and($this->manager->fresh()->canAccessPanel(Filament::getPanel('portal')))->toBeFalse()
        ->and($this->agent->fresh()->is_active)->toBeTrue()
        ->and(Ticket::active()->count())->toBe(0);
    livewire(TelcoPages\ListTelcos::class)->assertCanNotSeeTableRecords([$this->telco])->set('activeTab', 'archived')->assertCanSeeTableRecords([$this->telco]);
    $this->actingAs($this->staff->fresh())->get('/portal/tickets')->assertForbidden();

    Filament::setCurrentPanel('admin');
    $this->actingAs($this->admin);
    livewire(TelcoPages\ViewTelco::class, ['record' => $this->telco->id])->callAction('restore');

    expect($this->staff->fresh()->is_active)->toBeTrue()
        ->and($left->fresh()->is_active)->toBeFalse()
        ->and(Ticket::active()->count())->toBe(1);
});

it('lets only admins archive', function () {
    app(CompanyArchive::class)->archive($this->telco, User::factory()->role(Role::Supervisor)->create());
})->throws(AuthorizationException::class);

it('stops checking an archived company\'s LibreNMS', function () {
    Http::preventStrayRequests();
    $connection = LibrenmsConnection::create(['telco_id' => $this->telco->id, 'base_url' => 'https://nms.test', 'api_token' => 'x', 'is_enabled' => true]);
    app(CompanyArchive::class)->archive($this->telco, $this->admin);

    SyncLibreNmsDevices::dispatchSync($connection->id);

    expect(LibrenmsConnection::monitored()->count())->toBe(0);
    Http::assertNothingSent();
});

it('does not charge a company for the months it was archived', function () {
    $this->travelTo('2026-01-10 04:00:00');
    $retainer = Retainer::factory()->for($this->telco)->create(['starts_on' => '2026-01-01', 'ends_on' => null, 'cycle' => 'monthly']);
    $this->artisan('payments:check');
    app(CompanyArchive::class)->archive($this->telco, $this->admin);

    $this->travelTo('2026-05-10 04:00:00');
    $this->artisan('payments:check');
    expect($retainer->charges()->count())->toBe(1);

    app(CompanyArchive::class)->restore($this->telco, $this->admin);
    app(Ledger::class)->addCharges($retainer->fresh());
    expect($retainer->charges()->pluck('period_start')->map->toDateString()->sort()->values()->all())->toBe(['2026-01-01', '2026-05-01']);
});
