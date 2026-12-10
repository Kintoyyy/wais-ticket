<?php

use App\Enums\Role;
use App\Filament\Auth\AddContacts;
use App\Filament\Portal\Resources\ContactResource\Pages\ManageContacts;
use App\Models\Telco;
use App\Models\TelcoContact;
use App\Models\User;
use App\Notifications\Invite;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Filament::setCurrentPanel('portal');
    $this->telco = Telco::factory()->create();
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->person = fn (string $name, array $with = []) => ['name' => $name, 'escalation_level' => 1, 'phone' => '0917 000 0000', ...$with];
});

it('asks a new manager whom to call before anything else', function () {
    $this->actingAs($this->manager)->get('/portal/tickets')->assertRedirect('/portal/add-contacts');
    $this->get('/portal/add-contacts')->assertOk()->assertSee('Who should we call?');

    livewire(AddContacts::class)
        ->set('data.contacts', [($this->person)('Maria NOC', ['messenger' => 'm.me/maria.noc'])])
        ->call('save')->assertHasFormErrors(['contacts']);

    livewire(AddContacts::class)
        ->set('data.contacts', [($this->person)('Maria NOC', ['messenger' => 'm.me/maria.noc']), ($this->person)('Jun', ['phone' => ''])])
        ->call('save')->assertHasFormErrors();

    livewire(AddContacts::class)
        ->set('data.contacts', [($this->person)('Maria NOC', ['messenger' => 'm.me/maria.noc']), ($this->person)('Jun', ['escalation_level' => 2])])
        ->call('save')->assertHasNoFormErrors()->assertRedirect();

    expect($this->telco->contacts()->pluck('name')->all())->toBe(['Maria NOC', 'Jun'])
        ->and(TelcoContact::firstWhere('name', 'Maria NOC'))->messenger->toBe('https://m.me/maria.noc')->added_by_company->toBeTrue();
    $this->get('/portal/tickets')->assertOk();
});

it('asks only for what is missing, and only managers', function () {
    $this->telco->contacts()->create(['name' => 'Ana', 'phone' => '0917 111 1111']);
    $this->actingAs($this->manager);
    livewire(AddContacts::class)->assertCount('data.contacts', 1);

    $this->actingAs(User::factory()->forTelco($this->telco)->create())->get('/portal/tickets')->assertOk();
});

it('takes only Messenger or Facebook links', function (string $link, bool $isAccepted) {
    Telco::find($this->telco->id)->contacts()->createMany([['name' => 'A'], ['name' => 'B']]);
    $this->actingAs($this->manager);

    $page = livewire(ManageContacts::class)->callAction('create', ['name' => 'Jun', 'escalation_level' => 1, 'messenger' => $link]);
    $isAccepted ? $page->assertHasNoActionErrors() : $page->assertHasActionErrors(['messenger']);
})->with([
    ['https://www.facebook.com/jun.dc', true],
    ['https://m.me/jun.dc', true],
    ['messenger.com/t/123', true],
    ['https://evil.test/m.me/jun', false],
    ['javascript:alert(1)//facebook.com/x', false],
]);

it('invites the contacts the manager ticks, as people who can follow tickets', function () {
    Notification::fake();
    User::factory()->forTelco(Telco::factory()->create())->create(['email' => 'taken@other.test']);
    $this->actingAs($this->manager);
    $page = fn (array $jun) => livewire(AddContacts::class)->set('data.contacts', [($this->person)('Maria NOC'), ($this->person)('Jun', $jun)])->call('save');

    $page(['invite' => true])->assertHasFormErrors();
    $page(['invite' => true, 'email' => 'taken@other.test'])->assertHasFormErrors();
    expect($this->telco->contacts()->count())->toBe(0);

    livewire(AddContacts::class)->set('data.contacts', [
        ($this->person)('Maria NOC', ['invite' => true, 'manager' => true, 'email' => 'maria@newco.test']),
        ($this->person)('Jun', ['invite' => true, 'email' => 'jun@newco.test']),
    ])->call('save')->assertHasNoFormErrors()->assertNotified();
    expect(User::firstWhere('email', 'maria@newco.test')->role)->toBe(Role::TelcoManager);

    $jun = User::firstWhere('email', 'jun@newco.test');
    expect($jun)->telco_id->toBe($this->telco->id)->role->toBe(Role::TelcoUser)
        ->and(User::where('telco_id', $this->telco->id)->count())->toBe(3);
    Notification::assertSentTo($jun, Invite::class);
});

it('puts the manager first, and links people of theirs who already sign in instead of inviting them', function () {
    Notification::fake();
    $staffer = User::factory()->forTelco($this->telco)->create(['email' => 'esteban@newco.test']);
    $this->actingAs($this->manager);

    livewire(AddContacts::class)->assertSet('data.contacts', fn (array $contacts) => collect($contacts)->first()['email'] === $this->manager->email)
        ->set('data.contacts', [
            ($this->person)($this->manager->name, ['invite' => true, 'email' => strtoupper($this->manager->email)]),
            ($this->person)('Emmanuel', ['invite' => true, 'manager' => true, 'email' => 'Esteban@newco.test']),
        ])->call('save')->assertHasNoFormErrors();

    expect($this->telco->contacts()->count())->toBe(2)
        ->and($staffer->fresh()->role)->toBe(Role::TelcoManager)
        ->and(User::where('telco_id', $this->telco->id)->count())->toBe(2);
    Notification::assertNothingSentTo($staffer, Invite::class);
});
