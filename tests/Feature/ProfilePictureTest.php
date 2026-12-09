<?php

use App\Enums\Role;
use App\Filament\Auth\Profile;
use App\Filament\Auth\StaffProfile;
use App\Models\Telco;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Storage::fake('public');
    config(['app.require_staff_mfa' => false]);
});

it('lets anyone add a profile picture, and removes the old one', function (string $panel, string $page, Closure $person) {
    Filament::setCurrentPanel($panel);
    $this->actingAs($user = $person());

    livewire($page)->fillForm(['avatar_path' => UploadedFile::fake()->createWithContent('me.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='))])
        ->call('save')->assertHasNoFormErrors();

    $first = $user->refresh()->avatar_path;
    Storage::disk('public')->assertExists($first);
    expect($user->getFilamentAvatarUrl())->toEndWith($first);

    $user->update(['avatar_path' => null]);
    Storage::disk('public')->assertMissing($first);
})->with([
    'staff' => ['admin', StaffProfile::class, fn () => User::factory()->role(Role::Agent)->create()],
    'company' => ['portal', Profile::class, fn () => User::factory()->forTelco(Telco::factory()->create())->create()],
]);

it('refuses pictures that could carry scripts', function () {
    Filament::setCurrentPanel('portal');
    $this->actingAs(User::factory()->forTelco(Telco::factory()->create())->create());

    livewire(Profile::class)->fillForm(['avatar_path' => UploadedFile::fake()->createWithContent('me.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])
        ->call('save')->assertHasFormErrors(['avatar_path']);
});
