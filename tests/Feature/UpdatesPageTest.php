<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Settings\VersionAndUpdates;
use App\Models\User;
use Illuminate\Support\Facades\File;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->folder = sys_get_temp_dir().'/wais-updates-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->folder);
    config(['services.github.updates' => $this->folder, 'services.github.note' => "{$this->folder}/update-requested", 'app.require_staff_mfa' => false]);

    // What deploy.sh writes: commit, date and title, split by tabs.
    File::put("{$this->folder}/version", "2c76d71aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa\t2026-12-09T10:00:00+08:00\tMake the inbox and emails faster\n");

    $this->actingAs(User::factory()->role(Role::Admin)->create());
});

afterEach(fn () => File::deleteDirectory($this->folder));

it('shows the running version and what is newer on GitHub', function () {
    File::put("{$this->folder}/available", "9f1e2d3bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb\t2026-12-10T09:00:00+08:00\tShow the version in settings\n");

    livewire(VersionAndUpdates::class)
        ->assertSee(['2c76d71', 'Make the inbox and emails faster', '1 newer version', '9f1e2d3', 'Show the version in settings'])
        ->assertActionVisible('update')
        ->callAction('update')
        ->assertSee('Installing the newest version')
        ->assertActionHidden('update');

    expect("{$this->folder}/update-requested")->toBeFile();
});

it('asks the server to look on GitHub', function () {
    File::put("{$this->folder}/available", '');

    livewire(VersionAndUpdates::class)
        ->assertSee('Up to date')
        ->assertActionHidden('update')
        ->callAction('check')
        ->assertSee('Looking on GitHub now');

    expect("{$this->folder}/check-requested")->toBeFile();
});

it('explains how to turn it on when the server does not check', function () {
    livewire(VersionAndUpdates::class)
        ->assertSee(['2c76d71', 'sudo ./deploy.sh auto-update'])
        ->assertActionHidden('check')
        ->assertActionHidden('update');
});

it('warns when the hourly check has stopped', function () {
    File::put("{$this->folder}/available", '');
    touch("{$this->folder}/available", now()->subHours(4)->timestamp);

    livewire(VersionAndUpdates::class)->assertSee('The server stopped checking');
});

it('is only for admins', function () {
    $this->actingAs(User::factory()->role(Role::Agent)->create())
        ->get(VersionAndUpdates::getUrl(panel: 'admin'))
        ->assertForbidden();
});
