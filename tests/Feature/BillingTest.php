<?php

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\Role;
use App\Enums\TransactionType;
use App\Filament\Admin\Pages\Payments;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\RetainersRelationManager;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\TransactionsRelationManager;
use App\Models\Retainer;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\TimeEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\StaffAlert;
use App\Services\Billing\Ledger;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->on = fn (string $date) => $this->travelTo(CarbonImmutable::parse($date, 'Asia/Manila'));
    ($this->on)('2026-12-08 12:00');
    $this->telco = Telco::factory()->create();
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->ledger = app(Ledger::class);
    // A second call edits the same retainer.
    $this->retainer = fn (array $with = []) => $this->ledger->saveRetainer($this->telco, ['amount' => 50000, 'cycle' => 'monthly', 'due_day' => 5, 'starts_on' => '2026-12-01', ...$with], $this->admin, Retainer::first());
    $this->pay = fn (int $pesos, array $with = []) => $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => $pesos, 'occurred_on' => '2026-12-08', 'method' => 'bank', ...$with], $this->admin);
    $this->account = fn () => $this->ledger->account(Telco::find($this->telco->id));
    $this->tab = fn () => livewire(TransactionsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class]);
    $this->periods = fn () => Transaction::orderBy('id')->get()->map(fn (Transaction $t) => "{$t->period_start->toDateString()} {$t->period_end->toDateString()} due {$t->due_on->toDateString()}")->all();
});

it('charges each period once', function () {
    ($this->retainer)();
    $this->artisan('payments:check')->assertSuccessful();
    expect(($this->periods)())->toBe(['2026-12-01 2026-12-31 due 2026-12-05']);

    // Midnight in Manila, still the 31st in UTC.
    ($this->on)('2027-01-01 00:10');
    $this->artisan('payments:check')->assertSuccessful();
    $this->artisan('payments:check')->assertSuccessful();
    expect(($this->periods)())->toBe(['2026-12-01 2026-12-31 due 2026-12-05', '2027-01-01 2027-01-31 due 2027-01-05']);
});

it('works out periods and due dates', function (string $cycle, string $start, int $dueDay, array $expected) {
    ($this->retainer)(['cycle' => $cycle, 'starts_on' => $start, 'due_day' => $dueDay]);

    expect(($this->periods)())->toBe($expected);
})->with([
    'quarterly' => ['quarterly', '2026-07-01', 15, ['2026-07-01 2026-09-30 due 2026-07-15', '2026-10-01 2026-12-31 due 2026-10-15']],
    'yearly' => ['yearly', '2026-03-10', 10, ['2026-03-10 2027-03-09 due 2026-03-10']],
    'due early next month' => ['monthly', '2026-11-20', 5, ['2026-11-20 2026-12-19 due 2026-12-05']],
    'short months' => ['monthly', '2026-08-31', 31, ['2026-08-31 2026-09-29 due 2026-08-31', '2026-09-30 2026-10-30 due 2026-09-30', '2026-10-31 2026-11-29 due 2026-10-31', '2026-11-30 2026-12-30 due 2026-11-30']],
    'not started' => ['monthly', '2027-01-01', 5, []],
]);

it('stops charging when the retainer ends', function () {
    ($this->retainer)(['starts_on' => '2026-10-01', 'ends_on' => '2026-11-15']);

    expect(($this->periods)())->toHaveCount(2);
});

it('does not charge a period again after its charge is cancelled or the cycle changes', function () {
    ($this->retainer)();
    $this->ledger->void(Transaction::first(), 'Free month', $this->admin);

    ($this->retainer)(['cycle' => 'quarterly']);
    expect(Transaction::count())->toBe(1);

    ($this->on)('2027-01-02');
    $this->artisan('payments:check');
    expect(Transaction::latest('id')->first())->period_start->toDateString()->toBe('2027-01-01')->period_end->toDateString()->toBe('2027-03-31');
});

it('uses a new amount only for later charges', function () {
    ($this->retainer)();
    ($this->retainer)(['amount' => 60000.5]);
    ($this->on)('2027-01-02');
    $this->artisan('payments:check');

    expect(Transaction::orderBy('id')->pluck('amount')->all())->toBe([5000000, 6000050]);
});

it('refuses start dates that would charge by mistake', function (string $date) {
    ($this->retainer)();

    expect(fn () => ($this->retainer)(['starts_on' => $date]))->toThrow(ValidationException::class)
        ->and(Retainer::first()->starts_on->toDateString())->toBe('2026-12-01');
})->with(['years ago' => '2020-01-01', 'already charged' => '2026-12-15']);

it('covers the oldest charges first', function () {
    ($this->retainer)(['starts_on' => '2026-11-01']);
    ($this->pay)(70000);
    [$november, $december] = Transaction::orderBy('id')->pluck('id')->all();

    expect(Arr::except(($this->account)(), ['accounts', 'applied']))->toBe(['balance' => 3000000, 'overdue' => 3000000, 'unpaid' => [$november => 0, $december => 3000000], 'status' => PaymentStatus::Overdue]);
});

it('says how a company stands', function (PaymentStatus $expected, string $today, array $payments) {
    ($this->on)($today);
    ($this->retainer)();
    array_map(fn (int $pesos) => ($this->pay)($pesos), $payments);

    expect(($this->account)()['status'])->toBe($expected);
})->with([
    'not paid, not due' => [PaymentStatus::Unpaid, '2026-12-05', []],
    'part paid, not due' => [PaymentStatus::PartlyPaid, '2026-12-05', [10000]],
    'late' => [PaymentStatus::Overdue, '2026-12-06', [10000]],
    'paid' => [PaymentStatus::Paid, '2026-12-06', [10000, 40000]],
    'paid ahead' => [PaymentStatus::Paid, '2026-12-06', [90000]],
]);

it('counts refunds and discounts, and ignores cancelled entries', function () {
    ($this->retainer)();
    ($this->pay)(50000);
    $this->ledger->void(($this->pay)(999), 'Typed twice', $this->admin);
    $this->ledger->record($this->telco, TransactionType::Discount, ['amount' => 5000, 'occurred_on' => '2026-12-08', 'note' => 'Goodwill'], $this->admin);
    expect(($this->account)()['balance'])->toBe(-500000);

    $this->ledger->record($this->telco, TransactionType::Refund, ['amount' => 5000, 'occurred_on' => '2026-12-08', 'note' => 'Sent back'], $this->admin);
    expect(($this->account)())->balance->toBe(0)->status->toBe(PaymentStatus::Paid);
});

it('keeps every entry as it was written', function () {
    $payment = ($this->pay)(100);

    expect(fn () => $payment->update(['amount' => 1]))->toThrow(LogicException::class)
        ->and(fn () => $payment->fresh()->delete())->toThrow(LogicException::class);

    $this->ledger->void($payment->fresh(), 'Wrong company', $this->admin);
    expect(fn () => $payment->fresh()->update(['voided_at' => null]))->toThrow(LogicException::class)
        ->and($payment->fresh())->void_reason->toBe('Wrong company')->amount->toBe(10000);
});

it('refuses the same reference twice, unless the first was cancelled', function () {
    $first = ($this->pay)(100, ['reference' => 'OR-1']);
    expect(fn () => ($this->pay)(100, ['reference' => 'OR-1']))->toThrow(ValidationException::class);

    $this->ledger->void($first, 'Typo', $this->admin);
    expect(($this->pay)(200, ['reference' => 'OR-1'])->exists)->toBeTrue();
});

it('reminds admins when a payment is due, when late, then weekly', function () {
    ($this->on)('2026-12-01');
    ($this->retainer)();
    $supervisor = User::factory()->role(Role::Supervisor)->create();

    foreach (['2026-12-04' => 0, '2026-12-05' => 1, '2026-12-06' => 2, '2026-12-07' => 2, '2026-12-12' => 2, '2026-12-13' => 3] as $day => $expected) {
        ($this->on)("{$day} 08:00");
        $this->artisan('payments:check')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, StaffAlert::class, $expected);
    }

    Notification::assertNotSentTo($supervisor, StaffAlert::class);
    Notification::assertSentTo($this->admin, StaffAlert::class, fn (StaffAlert $n) => str_contains($n->body, "{$this->telco->name}: ₱50,000.00, due Dec 5"));
});

it('stops reminding once it is paid', function () {
    ($this->retainer)();
    ($this->pay)(50000);

    $this->artisan('payments:check');

    Notification::assertNothingSent();
});

it('compares included hours with the time staff logged this period', function () {
    $retainer = ($this->retainer)(['included_hours' => 10]);
    $ticket = Ticket::factory()->for($this->telco)->create();
    $log = fn (string $at, int $minutes) => TimeEntry::create(['ticket_id' => $ticket->id, 'user_id' => $this->admin->id, 'minutes' => $minutes])
        ->forceFill(['created_at' => CarbonImmutable::parse($at, 'Asia/Manila')->utc()])->save();
    $log('2026-12-01 00:30', 60);
    $log('2026-12-31 23:30', 30);
    $log('2026-11-30 23:30', 500);

    expect($this->ledger->minutesUsed($retainer))->toBe(90);
    $this->actingAs($this->admin);
    livewire(RetainersRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])->assertSee('1 h 30 min of 10 h');
});

it('lets an admin set up a retainer and record a payment with proof', function () {
    $this->actingAs($this->admin);

    livewire(RetainersRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->callTableAction('add', data: ['amount' => '50000', 'cycle' => 'monthly', 'starts_on' => '2026-12-01', 'due_day' => 5])->assertHasNoTableActionErrors()
        ->assertSee('Monthly retainer')->assertSee('₱50,000.00 monthly');

    ($this->tab)()
        ->assertSee('They owe ₱50,000.00, ₱50,000.00 of it overdue')->assertSee('Monthly retainer: ₱50,000.00 owed, ₱50,000.00 overdue')
        ->callTableAction('payment', data: ['amount' => '20000.50', 'occurred_on' => '2026-12-08', 'method' => 'gcash', 'reference' => 'G-1', 'proof_path' => UploadedFile::fake()->create('proof.pdf', 10, 'application/pdf')])->assertHasNoTableActionErrors()
        ->assertSee('They owe ₱29,999.50')->assertSee('Overdue')->assertSee('₱20,000.50 paid, ₱29,999.50 left')->assertSee('Ref. G-1');

    $payment = Transaction::where('type', TransactionType::Payment)->sole();
    expect($payment)->amount->toBe(2000050)->method->toBe(PaymentMethod::Gcash)->created_by_id->toBe($this->admin->id)->occurred_on->toDateString()->toBe('2026-12-08');
    $this->get(route('payments.proof', $payment))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('refuses amounts and dates that make no sense', function (array $bad, string $field) {
    $this->actingAs($this->admin);

    ($this->tab)()->callTableAction('payment', data: ['amount' => '100', 'occurred_on' => '2026-12-08', 'method' => 'cash', ...$bad])->assertHasTableActionErrors([$field]);

    expect(Transaction::count())->toBe(0);
})->with([
    'zero' => [['amount' => '0'], 'amount'], 'negative' => [['amount' => '-5'], 'amount'], 'half a centavo' => [['amount' => '1.005'], 'amount'],
    'future' => [['occurred_on' => '2026-12-09'], 'occurred_on'], 'no method' => [['method' => null], 'method'],
]);

it('lets an admin cancel an entry with a reason', function () {
    $payment = ($this->pay)(100);
    $this->actingAs($this->admin);

    ($this->tab)()->callTableAction('void', $payment, ['reason' => ''])->assertHasTableActionErrors(['reason']);
    ($this->tab)()->callTableAction('void', $payment, ['reason' => 'Bounced cheque'])->assertHasNoTableActionErrors()
        ->assertSee('Bounced cheque')->assertTableActionHidden('void', $payment->fresh());
});

it('will not read back another file as proof', function (string $path) {
    expect(fn () => ($this->pay)(100, ['proof_path' => $path]))->toThrow(ValidationException::class);
})->with(['attachments/secret.png', 'payment-proofs/../attachments/secret.png']);

it('lists who owes what', function () {
    $paid = Telco::factory()->create();
    Transaction::factory()->for($paid)->create(['amount' => 100]);
    $never = Telco::factory()->create();
    ($this->retainer)();
    $this->actingAs($this->admin);

    livewire(Payments::class)->assertCanSeeTableRecords([$this->telco, $paid], inOrder: true)->assertCanNotSeeTableRecords([$never])
        ->assertSeeInOrder(['Owed to us', '₱50,000.00', 'Overdue', '₱50,000.00', '1 bill past due', 'Received in December', '₱1.00']);
});

it('carries the balance through a statement', function () {
    ($this->retainer)(['starts_on' => '2026-11-01']);
    ($this->pay)(60000);
    $this->ledger->void(($this->pay)(5), 'Mistake', $this->admin);

    $statement = $this->ledger->statement($this->telco, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));

    expect($statement)->opening->toBe(5000000)->closing->toBe(4000000)
        ->and(array_column($statement['rows'], 'balance'))->toBe([10000000, 4000000]);

    $this->actingAs($this->admin)->get(route('statements.pdf', ['telco' => $this->telco, 'from' => '2026-12-01', 'until' => '2026-12-31']))->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('is for admins only', function (Role $role) {
    $payment = ($this->pay)(100, ['proof_path' => 'payment-proofs/x.png']);
    Storage::disk('local')->put('payment-proofs/x.png', 'x');
    $user = in_array($role, Role::staff(), true) ? User::factory()->role($role)->create() : User::factory()->forTelco($this->telco, $role)->create();
    $this->actingAs($user);

    $this->get('/admin/payments')->assertForbidden();
    $this->get(route('statements.pdf', ['telco' => $this->telco, 'from' => '2026-12-01', 'until' => '2026-12-31']))->assertForbidden();
    $this->get(route('payments.proof', $payment))->assertForbidden();
    expect(TransactionsRelationManager::canViewForRecord($this->telco, ViewTelco::class))->toBeFalse()
        ->and(fn () => $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => 1, 'occurred_on' => '2026-12-08'], $user))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->ledger->void($payment, 'x', $user))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->ledger->saveRetainer($this->telco, [], $user))->toThrow(AuthorizationException::class);
})->with(['supervisor' => Role::Supervisor, 'agent' => Role::Agent, 'company manager' => Role::TelcoManager, 'company staff' => Role::TelcoUser]);
