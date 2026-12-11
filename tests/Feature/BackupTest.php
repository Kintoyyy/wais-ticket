<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Settings\BackupSettings;
use App\Models\LibrenmsConnection;
use App\Models\Setting;
use App\Models\Telco;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Backup\BackupRequests;
use App\Services\Backup\Backups;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    $this->root = storage_path('framework/testing/backup-'.getmypid());
    $this->folder = "{$this->root}/backups";
    File::deleteDirectory($this->root);
    config([
        'support.backup' => ['path' => $this->folder, 'password' => 'lock-it-up-please', 'keep_days' => 14, 'at' => '02:00'],
        // Never the real upload folders.
        'filesystems.disks.local.root' => "{$this->root}/app/private",
        'filesystems.disks.public.root' => "{$this->root}/app/public",
        'app.require_staff_mfa' => false,
    ]);
    File::ensureDirectoryExists("{$this->root}/app/private/attachments");
    File::put("{$this->root}/app/private/attachments/router.rsc", '/ip address print');
    $this->backups = fn () => array_column(app(Backups::class)->all(), 'name');
});

afterEach(fn () => File::deleteDirectory($this->root));

/** Runs on a database file, as a server does: an in-memory test database can't be copied or replaced. */
function onDatabaseFile(Closure $work): mixed
{
    DB::rollBack();
    $file = test()->root.'/database.sqlite';
    touch($file);
    config(['database.connections.backup_test' => [...config('database.connections.sqlite'), 'database' => $file], 'database.default' => 'backup_test']);
    DB::purge('backup_test');
    Artisan::call('migrate', ['--force' => true]);

    try {
        return $work();
    } finally {
        DB::purge('backup_test');
        config(['database.default' => 'sqlite']);
        DB::beginTransaction();
    }
}

function useNewAppKey(): void
{
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    app()->forgetInstance('encrypter');
    Facade::clearResolvedInstance('encrypter');
}

it('saves the database, every file and the app key in one locked zip', function () {
    onDatabaseFile(fn () => $this->artisan('backup:run')->assertSuccessful()->run());

    $zip = new ZipArchive;
    $zip->open($this->folder.'/'.($this->backups)()[0]);
    expect(@$zip->getFromName('database.sqlite'))->toBeFalse();
    $zip->setPassword('lock-it-up-please');
    $manifest = json_decode($zip->getFromName('manifest.json'), true);

    expect($manifest)->database->toBe('database.sqlite')->files->toBe(1)->app_key->toBe(config('app.key'))
        ->and($zip->getFromName('files/private/attachments/router.rsc'))->toBe('/ip address print')
        ->and(fileperms($this->folder.'/'.($this->backups)()[0]) & 0777)->toBe(0600)
        ->and(app(Backups::class)->all()[0]['locked'])->toBeTrue();
});

it('leaves the app key out of a backup anyone could open', function () {
    config(['support.backup.password' => null]);
    onDatabaseFile(fn () => app(Backups::class)->create());

    $zip = new ZipArchive;
    $zip->open($this->folder.'/'.($this->backups)()[0]);
    expect(json_decode($zip->getFromName('manifest.json'), true)['app_key'])->toBeNull()
        ->and(app(Backups::class)->all()[0]['locked'])->toBeFalse();
});

it('brings everything back as it was, after saving how things are now', function () {
    onDatabaseFile(function () {
        $telco = Telco::factory()->create(['name' => 'Bits Fiber']);
        $name = basename(app(Backups::class)->create());

        $telco->update(['name' => 'Renamed']);
        Telco::factory()->create(['name' => 'Added later']);
        File::put("{$this->root}/app/private/attachments/router.rsc", 'changed');
        File::put("{$this->root}/app/private/attachments/new.txt", 'added later');

        $this->artisan('backup:restore', ['name' => $name, '--force' => true])->assertSuccessful();

        expect(Telco::pluck('name')->all())->toBe(['Bits Fiber'])
            ->and(File::get("{$this->root}/app/private/attachments/router.rsc"))->toBe('/ip address print')
            ->and(File::exists("{$this->root}/app/private/attachments/new.txt"))->toBeFalse()
            ->and(($this->backups)())->toHaveCount(2)
            ->and(collect(($this->backups)())->contains(fn ($n) => str_ends_with($n, '-before-restore.zip')))->toBeTrue();
    });
});

it('unlocks saved secrets on a server with a different key', function () {
    onDatabaseFile(function () {
        LibrenmsConnection::create(['telco_id' => Telco::factory()->create()->id, 'base_url' => 'https://nms.test', 'api_token' => 'TOKEN-123']);
        Setting::create(['key' => 'services.ai.key', 'value' => 'sk-secret']);
        $name = basename(app(Backups::class)->create());

        useNewAppKey();
        $result = app(Backups::class)->restore($name, safetyCopy: false);

        expect(LibrenmsConnection::sole()->api_token)->toBe('TOKEN-123')
            ->and(Setting::firstWhere('key', 'services.ai.key')->value)->toBe('sk-secret')
            ->and($result['warnings'])->toBe([]);
    });
});

it('warns when a backup without its key comes from another server', function () {
    config(['support.backup.password' => null]);

    onDatabaseFile(function () {
        Setting::create(['key' => 'services.ai.key', 'value' => 'sk-secret']);
        $name = basename(app(Backups::class)->create());

        useNewAppKey();

        expect(app(Backups::class)->restore($name, safetyCopy: false)['warnings'][0])->toContain('Enter them again');
    });
});

it('refuses the wrong password and files with unsafe names', function () {
    onDatabaseFile(fn () => app(Backups::class)->create());
    $name = ($this->backups)()[0];

    expect(app(Backups::class)->opens($name, 'wrong'))->toBeFalse()
        ->and(app(Backups::class)->opens($name))->toBeTrue();
    $this->artisan('backup:restore', ['name' => $name, '--password' => 'wrong', '--force' => true])->assertFailed();

    $zip = new ZipArchive;
    $zip->open("{$this->folder}/wais-2026-01-01-000000.zip", ZipArchive::CREATE);
    $zip->addFromString('database.sqlite', str_repeat('x', 64));
    $zip->addFromString('files/private/../../../escape.txt', 'no');
    $zip->close();

    expect(fn () => app(Backups::class)->restore('wais-2026-01-01-000000.zip', safetyCopy: false))->toThrow(Exception::class, 'unsafe name')
        ->and(fn () => app(Backups::class)->path('../.env'))->toThrow(Exception::class);
});

it('removes old copies but always keeps the last few', function () {
    File::ensureDirectoryExists($this->folder);
    foreach (range(1, 5) as $n) {
        touch("{$this->folder}/wais-2026-01-0{$n}-000000.zip");
    }
    touch("{$this->folder}/something-else.zip");

    onDatabaseFile(fn () => $this->artisan('backup:run')->assertSuccessful()->run());

    expect(($this->backups)())->toHaveCount(3)->toContain('wais-2026-01-05-000000.zip', 'wais-2026-01-04-000000.zip')
        ->and(File::exists("{$this->folder}/something-else.zip"))->toBeTrue();
});

it('tells supervisors when it fails', function () {
    $boss = User::factory()->role(Role::Supervisor)->create();
    File::ensureDirectoryExists(dirname($this->folder));
    File::put($this->folder, 'a file where the folder should be');

    $this->artisan('backup:run')->assertFailed();

    Notification::assertSentTo($boss, StaffAlert::class);
    File::delete($this->folder);
});

it('lists backups for admins, and makes or restores one when asked', function () {
    onDatabaseFile(function () {
        Filament::setCurrentPanel('admin');
        $admin = User::factory()->role(Role::Admin)->create();
        Telco::factory()->create(['name' => 'Bits Fiber']);
        $name = basename(app(Backups::class)->create());
        $this->actingAs($admin);

        livewire(BackupSettings::class)->assertSee('Saved backups')->assertCanSeeTableRecords([$name])
            ->callTableAction('backUpNow');
        expect(app(BackupRequests::class)->status()['state'])->toBe('waiting');
        $this->artisan('backup:work')->assertSuccessful();
        expect(app(BackupRequests::class)->status()['state'])->toBe('done')->and(($this->backups)())->toHaveCount(2);

        Telco::query()->update(['name' => 'Renamed']);
        livewire(BackupSettings::class)->callTableAction('restore', $name, ['confirm' => 'nope'])->assertHasTableActionErrors(['confirm']);
        livewire(BackupSettings::class)->callTableAction('restore', $name, ['confirm' => 'RESTORE'])->assertHasNoTableActionErrors();
        $this->artisan('backup:work')->assertSuccessful();

        expect(Telco::sole()->name)->toBe('Bits Fiber')
            ->and(app(BackupRequests::class)->status())->state->toBe('done')->message->toContain("Restored {$name}");

        $this->get(route('backups.download', $name))->assertOk()->assertDownload($name);
        $this->actingAs(User::factory()->role(Role::Supervisor)->create())->get(route('backups.download', $name))->assertForbidden();
    });
});
