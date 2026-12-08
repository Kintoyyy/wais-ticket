<?php

use App\Enums\Role;
use App\Models\User;
use App\Notifications\StaffAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->folder = storage_path('framework/testing/backups');
    File::deleteDirectory($this->folder);
    config(['support.backup' => ['path' => $this->folder, 'password' => 'lock', 'keep_days' => 14]]);
    $this->backups = fn () => collect(File::glob("{$this->folder}/wais-*.zip"))->map(fn ($p) => basename($p))->all();
});

afterEach(fn () => File::deleteDirectory($this->folder));

/** SQLite can't copy itself inside the test's transaction, and a test database in memory has no rows elsewhere. */
function outsideTransaction(Closure $work): mixed
{
    DB::rollBack();

    try {
        return $work();
    } finally {
        DB::beginTransaction();
    }
}

it('saves a locked copy that can be opened again', function () {
    outsideTransaction(fn () => $this->artisan('backup:run')->assertSuccessful()->run());

    $zip = new ZipArchive;
    $zip->open($this->folder.'/'.($this->backups)()[0]);
    expect(@$zip->getFromName('database.sqlite'))->toBeFalse();
    $zip->setPassword('lock');
    File::put("{$this->folder}/restored.sqlite", $zip->getFromName('database.sqlite'));
    $tables = (new PDO("sqlite:{$this->folder}/restored.sqlite"))->query("select name from sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

    expect($tables)->toContain('tickets', 'users')
        ->and(fileperms($this->folder.'/'.($this->backups)()[0]) & 0777)->toBe(0600);
})->skip(fn () => DB::getDriverName() !== 'sqlite', 'Restores a SQLite copy');

it('removes old copies but always keeps the last few', function () {
    File::ensureDirectoryExists($this->folder);
    foreach (range(1, 5) as $n) {
        touch("{$this->folder}/wais-2026-01-0{$n}-000000.zip", now()->subDays(100)->timestamp);
    }
    touch("{$this->folder}/something-else.zip", now()->subDays(100)->timestamp);

    outsideTransaction(fn () => $this->artisan('backup:run')->assertSuccessful()->run());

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
