<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\SystemCheck;
use App\Models\User;
use App\Notifications\StaffAlert;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->role(Role::Admin)->create(['ntfy_topic' => 'kent-pager']);
    $this->actingAs($this->admin);
    $this->fail = fn () => DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'mail', 'failed_at' => now(),
        'payload' => json_encode(['uuid' => (string) Str::uuid(), 'displayName' => 'App\\Notifications\\BillNotice', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['command' => serialize(new stdClass)]]),
        'exception' => "Symfony\\Component\\Mailer\\Exception\\TransportException: Connection to smtp.example.com refused\n#0 trace",
    ]);
});

it('shows what failed and lets an admin try it again or clear it', function () {
    ($this->fail)();
    ($this->fail)();

    livewire(SystemCheck::class)->assertSee('2 emails or alerts failed.')->assertActionVisible('retryFailed')
        ->mountAction('seeFailed')->assertMountedActionModalSee(['Bill Notice', 'Connection to smtp.example.com refused']);

    livewire(SystemCheck::class)->callAction('retryFailed');
    expect(DB::table('failed_jobs')->count())->toBe(0)->and(DB::table('jobs')->count())->toBe(2);

    ($this->fail)();
    livewire(SystemCheck::class)->callAction('clearFailed');
    expect(DB::table('failed_jobs')->count())->toBe(0);
    livewire(SystemCheck::class)->assertSee('None')->assertDontSee('Try them again');
});

it('reminds the people whose phones the pager can\'t ring', function () {
    config(['support.pager.enabled' => true]);
    $supervisor = User::factory()->role(Role::Supervisor)->create(['name' => 'Ana']);

    livewire(SystemCheck::class)->assertSee("These phones aren't set up yet: Ana")->callAction('remindPhones');

    Notification::assertSentTo($supervisor, StaffAlert::class, fn (StaffAlert $alert) => $alert->title === 'Set up your phone for the pager');
    Notification::assertNotSentTo($this->admin, StaffAlert::class);
});

it('points to the setting that fixes a check', function () {
    config(['services.telegram.bot_token' => null]);

    livewire(SystemCheck::class)->assertSee('Set up Telegram')->assertSee(route('filament.admin.settings.pages.telegram'));
});
