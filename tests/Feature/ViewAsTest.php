<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\AuditLog;
use App\Models\Telco;
use App\Models\User;
use App\Services\Support\ViewAs;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create(['show_billing' => true]);
    $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Kent']);
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create(['name' => 'Juan']);
});

it('lets an admin see the portal as a company manager, then go back', function () {
    $this->actingAs($this->admin);
    livewire(ListUsers::class)->callTableAction('viewAs', $this->manager)->assertRedirect(Filament::getPanel('portal')->getUrl());

    expect(auth()->id())->toBe($this->manager->id);
    $this->get(Filament::getPanel('portal')->getUrl().'/billing')->assertOk()->assertSee('Viewing as')->assertSee('Back to my account');

    $this->manager->update(['phone' => '0917 123 4567']);
    expect(AuditLog::where('subject_type', 'User')->where('action', 'updated')->sole())
        ->user_id->toBe($this->admin->id)->user_name->toBe('Kent, viewing as Juan');

    $this->post(route('view-as.stop'))->assertRedirect(route('filament.admin.resources.people.index'));
    expect(auth()->id())->toBe($this->admin->id)
        ->and(AuditLog::whereIn('action', ['viewed as', 'stopped viewing as'])->pluck('action')->all())->toBe(['viewed as', 'stopped viewing as']);
    $this->get('/admin')->assertOk()->assertDontSee('Back to my account');
});

it('skips their password, two-step and contacts prompts while viewing', function () {
    config(['app.require_staff_mfa' => true]);
    $agent = User::factory()->role(Role::Agent)->create(['temporary_password_until' => now()->addDay()]);

    $this->actingAs($this->admin);
    livewire(ListUsers::class)->callTableAction('viewAs', $agent);

    $this->get('/admin')->assertOk()->assertSee('Back to my account');
});

it('never views as another admin, and only admins can do it', function () {
    $this->actingAs($this->admin);
    livewire(ListUsers::class)->assertTableActionHidden('viewAs', User::factory()->role(Role::Admin)->create())
        ->assertTableActionHidden('viewAs', $this->admin)->assertTableActionVisible('viewAs', $this->manager);

    $supervisor = User::factory()->role(Role::Supervisor)->create();
    expect(app(ViewAs::class)->canView($supervisor, $this->manager))->toBeFalse()
        ->and(fn () => app(ViewAs::class)->start($supervisor, $this->manager))->toThrow(AuthorizationException::class);
    $this->actingAs($supervisor)->post(route('view-as.stop'))->assertForbidden();
});
