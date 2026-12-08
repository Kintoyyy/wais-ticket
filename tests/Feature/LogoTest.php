<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\TelcoResource\Pages\EditTelco;
use App\Models\Telco;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Storage::fake('public');
    Storage::fake('local');
    [$this->telco, $this->other] = Telco::factory()->count(2)->create()->all();
    $this->png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
});

it('shows the logo on both sign-in pages', function (string $panel) {
    $this->get("/{$panel}/login")->assertOk()->assertSee('/icons/logo.svg', false);
})->with(['admin', 'portal']);

it('shows a company its own uploaded logo, and nobody else\'s', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->role(Role::Supervisor)->create());
    livewire(EditTelco::class, ['record' => $this->telco->id])
        ->fillForm(['logo_path' => [UploadedFile::fake()->createWithContent('logo.png', $this->png)]])->call('save')->assertHasNoFormErrors();
    $path = $this->telco->fresh()->logo_path;
    Storage::disk('public')->assertExists($path);
    $this->get('/admin/companies')->assertOk()->assertSee(basename($path));

    $this->actingAs(User::factory()->forTelco($this->telco)->create())->get('/portal/tickets')->assertSee(basename($path));
    $this->actingAs(User::factory()->forTelco($this->other)->create())->get('/portal/tickets')->assertDontSee(basename($path));
});

it('refuses SVG logos', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(User::factory()->role(Role::Supervisor)->create());
    livewire(EditTelco::class, ['record' => $this->telco->id])
        ->fillForm(['logo_path' => [UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')]])
        ->call('save')->assertHasFormErrors(['logo_path']);

    expect($this->telco->fresh()->logo_path)->toBeNull();
});
