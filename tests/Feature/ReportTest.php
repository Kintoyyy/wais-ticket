<?php

use App\Enums\Role;
use App\Filament\Admin\Resources\MonthlyReportResource\Pages\ViewMonthlyReport;
use App\Models\MonthlyReport;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CompanyNotice;
use App\Notifications\StaffAlert;
use App\Services\Reports\MonthlyReports;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00', 'Asia/Manila'));
    $this->telco = Telco::factory()->withContacts()->create();
    $this->boss = User::factory()->role(Role::Supervisor)->create();
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->ticket = function (string $opened, array $with = []): Ticket {
        $opened = CarbonImmutable::parse($opened, 'Asia/Manila')->utc();

        return tap(Ticket::factory()->for($this->telco)->create(), fn (Ticket $t) => $t->forceFill(['created_at' => $opened, ...array_map(fn ($v) => $v instanceof Closure ? $v($opened) : $v, $with)])->save());
    };
    $this->november = fn () => app(MonthlyReports::class)->draft($this->telco, CarbonImmutable::parse('2026-11-15'))->data;
});

it('counts a month in local time, for one company', function () {
    ($this->ticket)('2026-11-01 00:30');
    ($this->ticket)('2026-11-30 23:30');
    ($this->ticket)('2026-12-01 00:30');
    ($this->ticket)('2026-11-10 09:00', ['merged_into_id' => Ticket::first()->id]);
    Ticket::factory()->create()->forceFill(['created_at' => '2026-11-10'])->save();

    expect(($this->november)()['opened'])->toBe(2);
});

it('measures speed, punctuality and ratings', function () {
    $fixedAfter = fn (int $minutes, int $due, ?int $stars) => ($this->ticket)('2026-11-10 09:00', [
        'status' => 'resolved', 'rating' => $stars,
        'first_responded_at' => fn ($o) => $o->addMinutes(10), 'response_due_at' => fn ($o) => $o->addMinutes(15),
        'resolved_at' => fn ($o) => $o->addMinutes($minutes), 'resolve_due_at' => fn ($o) => $o->addMinutes($due),
    ]);
    $fixedAfter(60, 100, 5);
    $fixedAfter(90, 100, 4);
    $fixedAfter(900, 100, null);

    expect(($this->november)())
        ->resolved->toBe(3)->response_minutes->toBe(10)->resolve_minutes->toBe(90)
        ->response_on_time->toBe(100)->resolve_on_time->toBe(66)->rating->toBe(4.5)->ratings->toBe(2);
});

it('drafts one report per company on the 1st and tells supervisors', function () {
    Telco::factory()->create(['is_active' => false]);

    $this->artisan('reports:make')->assertSuccessful();
    $this->artisan('reports:make')->assertSuccessful();

    expect(MonthlyReport::sole())->telco_id->toBe($this->telco->id)->shared_at->toBeNull()
        ->and(MonthlyReport::sole()->month->format('Y-m'))->toBe('2026-11');
    Notification::assertSentTo($this->boss, StaffAlert::class);
});

it('is frozen and emailed once shared', function () {
    $report = app(MonthlyReports::class)->draft($this->telco, CarbonImmutable::parse('2026-11-01'));
    Filament::setCurrentPanel('admin');
    $this->actingAs($this->boss);

    livewire(ViewMonthlyReport::class, ['record' => $report->id])
        ->callAction('edit', ['summary' => 'A quiet month', 'show_time' => false])->assertHasNoActionErrors()
        ->callAction('share')->assertActionHidden('share')->assertSee('A quiet month');
    ($this->ticket)('2026-11-10 09:00');

    expect(($this->november)()['opened'])->toBe(0);
    Notification::assertSentTo($this->manager, CompanyNotice::class);
});

it('gives the PDF only to us and that company\'s managers, once shared', function (string $who, bool $shared, bool $allowed) {
    $report = MonthlyReport::factory()->for($this->telco)->create(['shared_at' => $shared ? now() : null]);
    $this->actingAs(match ($who) {
        'ours' => $this->boss,
        'manager' => $this->manager,
        'staff' => User::factory()->forTelco($this->telco)->create(),
        'stranger' => User::factory()->forTelco(Telco::factory()->create(), Role::TelcoManager)->create(),
    });

    $response = $this->get(route('reports.pdf', $report));

    $allowed
        ? $response->assertOk()->assertHeader('content-type', 'application/pdf')
        : expect($response->status())->toBeIn([403, 404]);
})->with([
    ['ours', false, true], ['manager', true, true], ['manager', false, false], ['staff', true, false], ['stranger', true, false],
]);

it('lists only shared reports in the portal, for managers', function () {
    MonthlyReport::factory()->for($this->telco)->shared()->create(['month' => '2026-10-01']);
    MonthlyReport::factory()->for($this->telco)->create(['month' => '2026-09-01']);

    $this->actingAs($this->manager)->get('/portal/reports')->assertOk()->assertSee('October 2026')->assertDontSee('September 2026');
    $this->actingAs(User::factory()->forTelco($this->telco)->create())->get('/portal/reports')->assertForbidden();
});
