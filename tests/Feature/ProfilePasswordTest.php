<?php

use App\Enums\Role;
use App\Filament\Auth\StaffProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->user = User::factory()->role(Role::Agent)->create(['password' => 'password']));
});

it('keeps the password when all three boxes are left empty', function () {
    livewire(StaffProfile::class)->assertFormFieldVisible('currentPassword')->assertFormFieldVisible('passwordConfirmation')
        ->fillForm(['name' => 'New Name'])->call('save')->assertHasNoFormErrors();

    expect($this->user->refresh())->name->toBe('New Name')
        ->and(Hash::check('password', $this->user->password))->toBeTrue();
});

it('changes it only with the current password and a matching confirmation', function () {
    $new = 'N3w-pass-word-2026!';

    livewire(StaffProfile::class)->fillForm(['password' => $new])->call('save')
        ->assertHasFormErrors(['currentPassword' => 'required', 'passwordConfirmation' => 'required']);
    livewire(StaffProfile::class)->fillForm(['currentPassword' => 'wrong', 'password' => $new, 'passwordConfirmation' => $new])->call('save')
        ->assertHasFormErrors(['currentPassword']);
    livewire(StaffProfile::class)->fillForm(['currentPassword' => 'password', 'password' => $new, 'passwordConfirmation' => 'different'])->call('save')
        ->assertHasFormErrors(['password']);
    expect(Hash::check('password', $this->user->refresh()->password))->toBeTrue();

    livewire(StaffProfile::class)->fillForm(['currentPassword' => 'password', 'password' => $new, 'passwordConfirmation' => $new])->call('save')
        ->assertHasNoFormErrors();
    expect(Hash::check($new, $this->user->refresh()->password))->toBeTrue();
});
