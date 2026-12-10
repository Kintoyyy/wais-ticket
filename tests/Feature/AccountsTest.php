<?php

use App\Enums\Role;
use App\Filament\Auth\RequestPasswordReset;
use App\Filament\Auth\SetPassword;
use App\Filament\Portal\Resources\PersonResource\Pages as PersonPages;
use App\Models\Attachment;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\Invite;
use App\Services\People\UserAccounts;
use Filament\Auth\Notifications\ResetPassword;
use Filament\Auth\Notifications\VerifyEmail;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

const TEMPORARY = '/[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}/';

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Notification::fake();
    Filament::setCurrentPanel('portal');
    $this->telco = Telco::factory()->withContacts()->create();
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->accounts = app(UserAccounts::class);
    $this->add = fn (Role $role = Role::TelcoUser, ?User $by = null, string $email = 'new@example.com') => $this->accounts->create(
        ['name' => 'New', 'email' => $email, 'role' => $role, 'telco_id' => $this->telco->id], $by ?? $this->manager);
});

// Temporary passwords

it('shows a manager the temporary password of the staff they add', function () {
    $this->actingAs($this->manager);
    livewire(PersonPages\CreatePerson::class)
        ->fillForm(['name' => 'Ana', 'email' => 'ana@example.com', 'role' => 'telco_user'])->call('create')->assertHasNoFormErrors();

    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    $notice = collect($mailbox->pull())->firstWhere('title', 'Temporary password for Ana');
    preg_match(TEMPORARY, $notice['body'], $match);
    $user = User::firstWhere('email', 'ana@example.com');

    expect(Hash::check($match[0], $user->password))->toBeTrue()
        ->and($user->temporary_password_until)->not->toBeNull()
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->telco_id)->toBe($this->telco->id);
    Notification::assertSentTo($user, Invite::class);
});

it('makes new staff choose their own password, then lets them in without verifying', function () {
    [$user, $temporary] = ($this->add)();
    livewire(Login::class)->fillForm(['email' => $user->email, 'password' => $temporary])->call('authenticate')->assertHasNoFormErrors();
    $this->assertAuthenticatedAs($user);

    foreach (['/portal/tickets', '/portal/profile', '/portal/tickets/create'] as $page) {
        $this->get($page)->assertRedirect('/portal/set-password');
    }
    $this->get('/portal/set-password')->assertOk();

    $form = livewire(SetPassword::class);
    $form->fillForm(['password' => $temporary, 'password_confirmation' => $temporary])->call('save')->assertHasFormErrors(['password']);
    $form->fillForm(['password' => 'short', 'password_confirmation' => 'short'])->call('save')->assertHasFormErrors(['password']);
    $form->fillForm(['password' => 'my own password', 'password_confirmation' => 'something else'])->call('save')->assertHasFormErrors(['password']);
    expect($user->fresh()->temporary_password_until)->not->toBeNull();

    $form->fillForm(['password' => 'my own password', 'password_confirmation' => 'my own password'])->call('save')->assertHasNoFormErrors();
    expect(Hash::check('my own password', $user->fresh()->password))->toBeTrue()->and($user->fresh()->temporary_password_until)->toBeNull();
    $this->actingAs($user->fresh())->get('/portal/tickets')->assertOk();
    $this->get('/portal/set-password')->assertRedirect();
});

it('stops a temporary password working after seven days', function () {
    [$user] = ($this->add)();
    expect($user->canAccessPanel(Filament::getPanel('portal')))->toBeTrue();
    $this->travel(8)->days();
    expect($user->fresh()->canAccessPanel(Filament::getPanel('portal')))->toBeFalse();
});

it('keeps photos closed until the account is ready', function () {
    $ticket = Ticket::factory()->for($this->telco)->create();
    $file = Attachment::create(['ticket_id' => $ticket->id, 'path' => 'x', 'name' => 'x', 'mime_type' => 'image/png', 'size' => 1]);
    [$staff] = ($this->add)();
    $unverified = User::factory()->unverified()->forTelco($this->telco, Role::TelcoManager)->create();

    expect($staff->can('view', $file))->toBeFalse()->and($unverified->can('view', $file))->toBeFalse()->and($this->manager->can('view', $file))->toBeTrue();
});

it('lets the right people reset a password', function () {
    $staff = User::factory()->forTelco($this->telco)->create();
    $manager2 = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $outsider = User::factory()->forTelco(Telco::factory()->create())->create();

    $password = $this->accounts->resetPassword($staff, $this->manager);
    expect($password)->toMatch(TEMPORARY)->and(Hash::check($password, $staff->fresh()->password))->toBeTrue()
        ->and($staff->fresh()->temporary_password_until)->not->toBeNull();

    foreach ([$manager2, $outsider, $this->admin, $this->manager] as $target) {
        expect(fn () => $this->accounts->resetPassword($target, $this->manager))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $this->accounts->resetPassword($manager2, $staff))->toThrow(AuthorizationException::class)
        ->and($this->accounts->resetPassword($manager2, $this->admin))->toMatch(TEMPORARY);
});

it('shows the new password when a manager resets one', function () {
    $staff = User::factory()->forTelco($this->telco)->create();
    $peer = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->actingAs($this->manager);

    livewire(PersonPages\EditPerson::class, ['record' => $staff->id])->callAction('resetPassword')->assertNotified("Temporary password for {$staff->name}");
    livewire(PersonPages\EditPerson::class, ['record' => $peer->id])->assertActionHidden('resetPassword');
});

// Invites

it('lets a new person in through their emailed invite, until they choose a password', function (Role $role, string $panel) {
    [$user, $temporary] = ($this->add)($role, $this->admin);
    Notification::assertSentTo($user, Invite::class);
    $link = (new Invite)->toMail($user)->viewData['url'];

    // Someone else is signed in on that computer.
    $this->actingAs($this->manager)->get($link)->assertRedirect("/{$panel}");
    $this->assertAuthenticatedAs($user);
    expect($user->fresh()->email_verified_at)->not->toBeNull();
    $this->get("/{$panel}/tickets")->assertRedirect("/{$panel}/set-password");

    $user->fresh()->update(['password' => 'my own password']);
    auth()->logout();
    $this->get($link)->assertRedirect("/{$panel}/login");
    $this->assertGuest();
})->with([[Role::TelcoUser, 'portal'], [Role::TelcoManager, 'portal'], [Role::Admin, 'admin'], [Role::Agent, 'admin']]);

it('shows the company\'s details in an invite', function () {
    Storage::fake('public');
    $this->telco->update(['name' => "O'Net <b>Telecom</b>", 'logo_path' => 'logo.png', 'account_manager_id' => $this->admin->id]);
    Storage::disk('public')->put('logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    config(['support.email' => 'support@wais.test']);
    [$user] = ($this->add)();

    Notification::assertSentTo($user, function (Invite $invite) use ($user) {
        $mail = $invite->toMail($user->fresh());

        expect($mail->subject)->toContain("O'Net")
            ->and((string) $mail->render())->toContain(e($this->telco->name), e($this->manager->name), e($this->admin->name), 'support@wais.test', 'Company staff', e($mail->viewData['url']), 'data:image/png')
            ->not->toContain('<b>Telecom</b>');

        return true;
    });
});

it('refuses an invite that should not work', function (string $problem) {
    [$user] = ($this->add)();
    $link = (new Invite)->toMail($user)->viewData['url'];

    match ($problem) {
        'expired' => $this->travel(8)->days(),
        'tampered with' => $link .= 'x',
        'new address' => $user->update(['email' => 'other@example.com']),
        'turned off' => $user->forceFill(['is_active' => false])->save(),
        'company turned off' => $user->telco->update(['is_active' => false]),
        // Otherwise it would skip their second step.
        'has two-step sign-in' => $user->saveAppAuthenticationSecret('secret'),
    };

    $this->get($link)->assertRedirect('/portal/login');
    $this->assertGuest();
    expect($user->fresh()->email_verified_at)->toBeNull();
})->with(['expired', 'tampered with', 'new address', 'turned off', 'company turned off', 'has two-step sign-in']);

// Email verification

it('holds unverified managers and admins at the verification page', function (Role $role, string $panel) {
    $user = $role->isStaff() ? User::factory()->unverified()->role($role)->create() : User::factory()->unverified()->forTelco($this->telco, $role)->create();
    $this->actingAs($user)->get("/{$panel}/tickets")->assertRedirect("/{$panel}/email-verification/prompt");
    $this->get("/{$panel}/email-verification/prompt")->assertOk();

    $this->get(Filament::getPanel($panel)->getVerifyEmailUrl($user))->assertRedirect();
    expect($user->fresh()->email_verified_at)->not->toBeNull();
    $this->actingAs($user->fresh())->get("/{$panel}/tickets")->assertOk();
})->with([[Role::TelcoManager, 'portal'], [Role::Admin, 'admin']]);

it('lets everyone else in without verifying', function (Role $role, string $panel) {
    $user = $role->isStaff() ? User::factory()->unverified()->role($role)->create() : User::factory()->unverified()->forTelco($this->telco, $role)->create();
    $this->actingAs($user)->get("/{$panel}/tickets")->assertOk();
})->with([[Role::TelcoUser, 'portal'], [Role::Agent, 'admin'], [Role::Supervisor, 'admin']]);

it('takes a new manager through password, then verification, without going in circles', function () {
    [$user] = ($this->add)(Role::TelcoManager, $this->admin);

    $this->actingAs($user)->get('/portal/tickets')->assertRedirect('/portal/set-password');
    $this->get('/portal/email-verification/prompt')->assertRedirect('/portal/set-password');
    $this->get('/portal/set-password')->assertOk();
    livewire(SetPassword::class)->fillForm(['password' => 'my own password', 'password_confirmation' => 'my own password'])->call('save')->assertHasNoFormErrors();

    $this->actingAs($user->fresh())->get('/portal/tickets')->assertRedirect('/portal/email-verification/prompt');
});

it('rejects someone else\'s or a tampered verification link', function () {
    $user = User::factory()->unverified()->forTelco($this->telco, Role::TelcoManager)->create();
    $url = Filament::getPanel('portal')->getVerifyEmailUrl($user);

    $this->actingAs($this->manager)->get($url)->assertForbidden();
    $this->actingAs($user)->get($url.'x')->assertForbidden();
    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('asks for verification after a promotion or a new address', function () {
    $staff = User::factory()->unverified()->forTelco($this->telco)->create();
    $data = ['name' => $staff->name, 'email' => $staff->email, 'role' => Role::TelcoManager];
    $this->accounts->update($staff, $data, $this->manager);
    Notification::assertSentTo($staff, VerifyEmail::class);
    expect($staff->fresh()->hasVerifiedEmail())->toBeFalse();

    $peer = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->accounts->update($peer, ['name' => 'P', 'email' => 'changed@example.com', 'role' => Role::TelcoManager], $this->manager);
    Notification::assertSentTo($peer, VerifyEmail::class);
    expect($peer->fresh()->email_verified_at)->toBeNull();
});

it('emails password resets only to verified addresses', function () {
    $unverified = User::factory()->unverified()->forTelco($this->telco)->create();
    foreach ([$unverified, $this->manager] as $user) {
        livewire(RequestPasswordReset::class)->fillForm(['email' => $user->email])->call('request');
    }

    Notification::assertNotSentTo($unverified, ResetPassword::class);
    Notification::assertSentTo($this->manager, ResetPassword::class);
});
