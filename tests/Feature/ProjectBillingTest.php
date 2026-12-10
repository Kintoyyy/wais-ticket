<?php

use App\Enums\Role;
use App\Enums\TransactionType;
use App\Filament\Admin\Pages\Payments;
use App\Filament\Admin\Resources\TelcoResource\Pages\ViewTelco;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\PaymentSubmissionsRelationManager;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\ProjectsRelationManager;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\RetainersRelationManager;
use App\Filament\Admin\Resources\TelcoResource\RelationManagers\TransactionsRelationManager;
use App\Filament\Portal\Pages\Billing;
use App\Models\PaymentSubmission;
use App\Models\Project;
use App\Models\Telco;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\BillNotice;
use App\Notifications\DuesNotice;
use App\Notifications\ReceiptNotice;
use App\Notifications\StaffAlert;
use App\Services\Billing\Bills;
use App\Services\Billing\Ledger;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    config(['app.require_staff_mfa' => false, 'support.billing.payment_details' => 'BDO 0012 3456 7890']);
    Filament::setCurrentPanel('admin');
    $this->travelTo(CarbonImmutable::parse('2026-12-08 12:00', 'Asia/Manila'));
    $this->telco = Telco::factory()->create(['billing_email' => 'accounting@bits.test', 'show_billing' => true]);
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->kent = User::factory()->role(Role::Agent)->create(['name' => 'Kent', 'payment_details' => 'GCash 0917 000 1111']);
    $this->manager = User::factory()->forTelco($this->telco, Role::TelcoManager)->create();
    $this->ledger = app(Ledger::class);
    $this->project = fn (array $stages, array $with = []) => $this->ledger->saveProject($this->telco, [
        'title' => 'Server revamp', 'agreed_on' => '2026-12-01', 'stages' => $stages, ...$with,
    ], $this->admin, $with['project'] ?? null);
    $this->pay = fn (int $pesos, ?string $for = null) => $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => $pesos, 'occurred_on' => '2026-12-08', 'method' => 'bank', 'for' => $for], $this->admin);
    $this->account = fn () => $this->ledger->account(Telco::find($this->telco->id));
});

it('splits a total into equal monthly payments, with leftover centavos on the last', function () {
    expect(Ledger::equalStages('1000.00', 3, '2027-01-31'))->toBe([
        ['label' => 'Payment 1 of 3', 'amount' => '333.33', 'due_on' => '2027-01-31'],
        ['label' => 'Payment 2 of 3', 'amount' => '333.33', 'due_on' => '2027-02-28'],
        ['label' => 'Payment 3 of 3', 'amount' => '333.34', 'due_on' => '2027-03-31'],
    ]);
});

it('keeps each project and retainer paid to its own account', function () {
    $project = ($this->project)([['label' => 'Downpayment', 'amount' => 100000, 'due_on' => '2026-12-05'], ['amount' => 580000, 'due_on' => '2027-03-28']], ['payee_id' => $this->kent->id]);
    $retainer = $this->ledger->saveRetainer($this->telco, ['amount' => 20000, 'cycle' => 'monthly', 'due_day' => 1, 'starts_on' => '2026-12-01'], $this->admin);

    // Older than the downpayment, but a payment for the project only counts there.
    ($this->pay)(100000, "project:{$project->id}");
    $accounts = ($this->account)()['accounts'];

    expect($accounts["project:{$project->id}"])->toBe(['balance' => 58000000, 'overdue' => 0])
        ->and($accounts["retainer:{$retainer->id}"])->toBe(['balance' => 2000000, 'overdue' => 2000000])
        ->and($project->stages()->pluck('note')->all())->toBe(['Downpayment', 'Payment 2 of 2']);

    // One for nothing in particular covers the oldest bill anywhere.
    ($this->pay)(20000);
    expect(($this->account)()['accounts']["retainer:{$retainer->id}"]['balance'])->toBe(0);
});

it('lets unpaid stages change but keeps paid ones as they are', function () {
    $project = ($this->project)([['label' => 'Downpayment', 'amount' => 100000, 'due_on' => '2026-12-05'], ['label' => 'Balance', 'amount' => 580000, 'due_on' => '2027-03-28']]);
    [$down, $balance] = $project->stages()->pluck('id')->all();
    ($this->pay)(50000, "project:{$project->id}");

    expect(fn () => ($this->project)([['id' => $down, 'label' => 'Downpayment', 'amount' => 90000, 'due_on' => '2026-12-05']], ['project' => $project]))
        ->toThrow(ValidationException::class, 'has a payment on it');

    ($this->project)([
        ['id' => $down, 'label' => 'Downpayment', 'amount' => 100000, 'due_on' => '2026-12-05'],
        ...Ledger::equalStages(580000, 2, '2027-01-15'),
    ], ['project' => $project]);

    expect(Transaction::find($balance)->voided_at)->not->toBeNull()
        ->and($project->stages()->get()->map(fn ($s) => "{$s->note} {$s->amount} {$s->due_on->toDateString()}")->all())
        ->toBe(['Downpayment 10000000 2026-12-05', 'Payment 1 of 2 29000000 2027-01-15', 'Payment 2 of 2 29000000 2027-02-15']);
});

it('cancels only the stages nothing was paid on', function () {
    $project = ($this->project)([['amount' => 100000, 'due_on' => '2026-12-05'], ['amount' => 580000, 'due_on' => '2027-03-28']]);
    ($this->pay)(100000, "project:{$project->id}");

    $this->ledger->cancelProject($project, 'Client stopped the work', $this->admin);

    expect($project->fresh()->cancelled_at)->not->toBeNull()
        ->and($project->stages()->count())->toBe(1)
        ->and(($this->account)()['balance'])->toBe(0);
});

it('refuses payees outside our team and shares over 100%', function (array $with) {
    expect(fn () => $this->ledger->saveRetainer($this->telco, ['amount' => 1000, 'cycle' => 'monthly', 'due_day' => 1, 'starts_on' => '2026-12-01', ...$with], $this->admin))
        ->toThrow(ValidationException::class);
})->with([
    'company user as payee' => fn () => ['payee_id' => $this->manager->id],
    'over 100%' => fn () => ['split' => [['user_id' => $this->kent->id, 'percent' => 60], ['user_id' => $this->admin->id, 'percent' => 50]]],
    'same person twice' => fn () => ['split' => [['user_id' => $this->kent->id, 'percent' => 10], ['user_id' => $this->kent->id, 'percent' => 10]]],
]);

it('lets an admin add a project split into monthly payments, and several retainers', function () {
    $this->actingAs($this->admin);

    livewire(ProjectsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->callTableAction('add', data: ['title' => 'Server revamp', 'payee_id' => $this->kent->id, 'agreed_on' => '2026-12-01', 'stages' => Ledger::equalStages(680000, 4, '2027-01-05')])
        ->assertHasNoTableActionErrors()
        ->assertSee('Server revamp')->assertSee('Paid to Kent')->assertSee('₱680,000.00')->assertSee('Next: ₱170,000.00, due Jan 5, 2027');

    $retainers = livewire(RetainersRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class]);
    $retainers->callTableAction('add', data: ['title' => 'Kent support', 'payee_id' => $this->kent->id, 'amount' => '15000', 'cycle' => 'monthly', 'starts_on' => '2027-01-01', 'due_day' => 5])->assertHasNoTableActionErrors();
    $retainers->callTableAction('add', data: ['title' => 'Team support', 'amount' => '30000', 'cycle' => 'monthly', 'starts_on' => '2027-01-01', 'due_day' => 5,
        'split' => [['user_id' => $this->kent->id, 'percent' => 40]]])->assertHasNoTableActionErrors()
        ->assertSee('Kent support')->assertSee('shared: Kent 40%');

    expect(Project::sole()->stages()->sum('amount'))->toBe(68000000)
        ->and($this->telco->retainers()->count())->toBe(2);
});

it('emails each bill with its PDF a week before it is due, then weekly once late', function () {
    config(['support.billing.days_before' => 7]);
    $project = ($this->project)([['amount' => 100000, 'due_on' => '2026-12-14'], ['amount' => 580000, 'due_on' => '2027-03-28']], ['payee_id' => $this->kent->id]);
    [$first, $second] = $project->stages()->get();
    $bills = app(Bills::class);

    expect($bills->sendDue())->toBe(['sent' => 1, 'reminded' => 0])->and($bills->sendDue())->toBe(['sent' => 0, 'reminded' => 0]);
    Notification::assertSentTo($this->manager, BillNotice::class, fn (BillNotice $n) => $n->bill->is($first) && ! $n->isReminder);
    Notification::assertSentTo(new AnonymousNotifiable, BillNotice::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'accounting@bits.test');
    expect($second->fresh()->billed_at)->toBeNull();

    $mail = (new BillNotice($first->fresh()))->toMail($this->manager);
    expect($mail->subject)->toContain('B-')->toContain('₱100,000.00 due Dec 14')
        ->and($mail->rawAttachments[0]['name'])->toEndWith('.pdf')
        ->and(implode("\n", $mail->viewData))->toContain('Pay to: Kent')->toContain('GCash 0917 000 1111');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00', 'Asia/Manila'));
    expect($bills->sendDue())->toBe(['sent' => 0, 'reminded' => 1]);
    $this->travelTo(CarbonImmutable::parse('2026-12-20 08:00', 'Asia/Manila'));
    expect($bills->sendDue())->toBe(['sent' => 0, 'reminded' => 0]);

    ($this->pay)(100000, "project:{$project->id}");
    $this->travelTo(CarbonImmutable::parse('2026-12-24 08:00', 'Asia/Manila'));
    expect($bills->sendDue())->toBe(['sent' => 0, 'reminded' => 0]);

    config(['support.billing.company_emails' => false]);
    $this->travelTo(CarbonImmutable::parse('2027-03-22 08:00', 'Asia/Manila'));
    expect($bills->sendDue())->toBe(['sent' => 0, 'reminded' => 0]);
});

it('shows a bill only to our admins and that company\'s managers', function () {
    $project = ($this->project)([['amount' => 100000, 'due_on' => '2026-12-14']]);
    $bill = $project->stages()->first();
    $other = User::factory()->forTelco(Telco::factory()->create(), Role::TelcoManager)->create();

    $this->actingAs($this->admin)->get(route('bills.pdf', $bill))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->actingAs($this->manager)->get(route('bills.pdf', $bill))->assertOk();
    // Another company's bill isn't even there for them.
    $this->actingAs($other)->get(route('bills.pdf', $bill))->assertNotFound();
    $this->actingAs(User::factory()->forTelco($this->telco)->create())->get(route('bills.pdf', $bill))->assertForbidden();
});

it('shows managers what they owe and where to pay, and takes their proof', function () {
    $project = ($this->project)([['label' => 'Downpayment', 'amount' => 100000, 'due_on' => '2026-12-05']], ['payee_id' => $this->kent->id]);
    $this->ledger->saveRetainer($this->telco, ['amount' => 30000, 'cycle' => 'monthly', 'due_day' => 20, 'starts_on' => '2026-12-01',
        'split' => [['user_id' => $this->kent->id, 'percent' => 40]]], $this->admin);
    Filament::setCurrentPanel('portal');
    $this->actingAs($this->manager);

    livewire(Billing::class)
        ->assertSee('Server revamp: Downpayment')->assertSee('₱130,000.00')->assertSee('(overdue)')
        ->assertSee('GCash 0917 000 1111')->assertSee('BDO 0012 3456 7890')->assertDontSee('40%')
        ->callAction('sendProof', data: ['for' => "project:{$project->id}", 'amount' => '100000', 'paid_on' => '2026-12-08', 'method' => 'gcash', 'reference' => 'GC-77',
            'proof_path' => UploadedFile::fake()->create('receipt.pdf', 10, 'application/pdf')])
        ->assertHasNoActionErrors()->assertSee('Being checked');

    $submission = PaymentSubmission::sole();
    expect($submission)->status->toBe(PaymentSubmission::PENDING)->project_id->toBe($project->id)->amount->toBe(10000000)
        ->and(Transaction::where('type', TransactionType::Payment)->count())->toBe(0);
    Notification::assertSentTo($this->admin, StaffAlert::class);
    $this->get(route('payments.sent-proof', $submission))->assertOk();

    $this->actingAs(User::factory()->forTelco($this->telco)->create());
    expect(Billing::canAccess())->toBeFalse();
});

it('records the payment when an admin accepts the proof, and only once', function () {
    $project = ($this->project)([['amount' => 100000, 'due_on' => '2026-12-05']]);
    Storage::disk('local')->put('payment-proofs/r.jpg', 'x');
    $submission = $this->ledger->submitProof($this->telco, ['for' => "project:{$project->id}", 'amount' => 100000, 'paid_on' => '2026-12-08', 'method' => 'gcash', 'reference' => 'GC-77', 'proof_path' => 'payment-proofs/r.jpg'], $this->manager);
    $this->actingAs($this->admin);

    livewire(PaymentSubmissionsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->callTableAction('accept', $submission, ['amount' => '99000'])->assertHasNoTableActionErrors()
        ->assertSee('Accepted');

    expect(Transaction::where('type', TransactionType::Payment)->sole())->amount->toBe(9900000)->project_id->toBe($project->id)->reference->toBe('GC-77')
        ->and(($this->account)()['balance'])->toBe(100000)
        ->and(fn () => $this->ledger->accept($submission, $this->admin))->toThrow(ValidationException::class);

    $other = $this->ledger->submitProof($this->telco, ['amount' => 500, 'paid_on' => '2026-12-08', 'method' => 'cash', 'proof_path' => 'payment-proofs/r.jpg'], $this->manager);
    $this->ledger->reject($other, 'Nothing arrived', $this->admin);
    expect($other->fresh())->status->toBe(PaymentSubmission::REJECTED)->reject_reason->toBe('Nothing arrived');
});

it('refuses proof from anyone but the company\'s managers, and for another company\'s project', function () {
    $foreign = Project::factory()->create();
    $data = ['amount' => 100, 'paid_on' => '2026-12-08', 'method' => 'cash', 'proof_path' => 'payment-proofs/r.jpg'];

    expect(fn () => $this->ledger->submitProof($this->telco, $data, User::factory()->forTelco($this->telco)->create()))->toThrow(HttpException::class)
        ->and(fn () => $this->ledger->submitProof($this->telco, [...$data, 'for' => "project:{$foreign->id}"], $this->manager))->toThrow(ValidationException::class)
        ->and(fn () => $this->ledger->submitProof($this->telco, [...$data, 'proof_path' => 'attachments/x.png'], $this->manager))->toThrow(ValidationException::class);
});

it('loads the payments list for a company with a project but no retainer', function () {
    $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => 100000, 'occurred_on' => '2026-11-29', 'method' => 'cash'], $this->admin);
    ($this->project)([['amount' => 136000, 'due_on' => '2027-01-29']]);
    $this->actingAs($this->admin);

    livewire(TransactionsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->assertOk()->assertSee('Server revamp: ₱36,000.00 owed');

    Filament::setCurrentPanel('portal');
    $this->actingAs($this->manager);
    livewire(Billing::class)->assertOk()->assertSee('Server revamp');
});

it('lets an admin delete test entries, projects, retainers, or all billing, with their proof', function () {
    Storage::disk('local')->put('payment-proofs/a.jpg', 'x');
    $project = ($this->project)([['amount' => 1000, 'due_on' => '2027-01-29']]);
    $retainer = $this->ledger->saveRetainer($this->telco, ['amount' => 500, 'cycle' => 'monthly', 'due_day' => 5, 'starts_on' => '2026-12-01'], $this->admin);
    $payment = $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => 100, 'occurred_on' => '2026-12-08', 'method' => 'cash', 'proof_path' => 'payment-proofs/a.jpg'], $this->admin);
    $this->actingAs($this->admin);
    $tab = fn () => livewire(TransactionsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class]);

    $tab()->callTableAction('delete', $payment)->assertHasNoTableActionErrors();
    expect(Transaction::find($payment->id))->toBeNull();
    Storage::disk('local')->assertMissing('payment-proofs/a.jpg');

    livewire(ProjectsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])->callTableAction('delete', $project);
    livewire(RetainersRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])->callTableAction('delete', $retainer);
    expect(Project::count())->toBe(0)->and($this->telco->retainers()->count())->toBe(0)->and(Transaction::count())->toBe(0);

    ($this->project)([['amount' => 1000, 'due_on' => '2027-01-29']]);
    $this->ledger->submitProof($this->telco, ['amount' => 100, 'paid_on' => '2026-12-08', 'method' => 'cash', 'proof_path' => 'payment-proofs/b.jpg'], $this->manager);
    $tab()->callTableAction('deleteAll', data: ['confirm' => 'nope'])->assertHasTableActionErrors(['confirm']);
    expect(Transaction::count())->toBe(1);

    $tab()->callTableAction('deleteAll', data: ['confirm' => $this->telco->code])->assertHasNoTableActionErrors();
    expect(Transaction::count() + Project::count() + PaymentSubmission::count())->toBe(0);

    expect(fn () => $this->ledger->deleteAllBilling($this->telco, User::factory()->role(Role::Supervisor)->create()))->toThrow(AuthorizationException::class);
});

it('keeps billing from a company until we turn it on', function () {
    $this->telco->update(['show_billing' => false]);
    $bill = ($this->project)([['amount' => 1000, 'due_on' => '2026-12-10']])->stages()->first();

    expect(app(Bills::class)->sendDue())->toBe(['sent' => 0, 'reminded' => 0])
        ->and(app(Bills::class)->send($bill))->toBeFalse()
        ->and(fn () => $this->ledger->submitProof($this->telco, ['amount' => 1, 'paid_on' => '2026-12-08', 'method' => 'cash', 'proof_path' => 'payment-proofs/a.jpg'], $this->manager))->toThrow(HttpException::class);
    Notification::assertNothingSent();

    $this->actingAs($this->manager);
    expect(Billing::canAccess())->toBeFalse();
    $this->get(route('bills.pdf', $bill))->assertForbidden();
    $this->actingAs($this->admin)->get(route('bills.pdf', $bill))->assertOk();
});

it('follows each company\'s own bill email settings', function () {
    $project = ($this->project)([['amount' => 1000, 'due_on' => '2026-12-20']]);

    $this->telco->update(['email_bills' => false]);
    expect(app(Bills::class)->sendDue())->toBe(['sent' => 0, 'reminded' => 0]);

    $this->telco->update(['email_bills' => true, 'bill_days_before' => 14]);
    expect(app(Bills::class)->sendDue())->toBe(['sent' => 1, 'reminded' => 0])
        ->and($project->stages()->first()->billed_at)->not->toBeNull();
});

it('shows where to pay, with QR codes and the company\'s instructions', function () {
    Storage::fake('public');
    Storage::disk('public')->put('payment-qr/gcash.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
    $this->kent->update(['ways_to_pay' => [
        ['name' => 'GCash', 'account' => 'Kent, 0917 000 1111', 'qr' => 'payment-qr/gcash.png'],
        ['name' => 'BPI', 'account' => '1234 5678 90', 'qr' => '../.env'],
    ]]);
    $this->telco->update(['billing_instructions' => 'Use your company code as the reference.']);
    $bill = ($this->project)([['amount' => 1000, 'due_on' => '2026-12-20']], ['payee_id' => $this->kent->id])->stages()->first();

    expect(Ledger::waysToPay($this->kent->fresh()))->toBe([
        ['name' => 'GCash', 'account' => 'Kent, 0917 000 1111', 'qr' => 'payment-qr/gcash.png'],
        ['name' => 'BPI', 'account' => '1234 5678 90', 'qr' => null],
    ]);
    $this->actingAs($this->admin)->get(route('bills.pdf', $bill))->assertOk();

    Filament::setCurrentPanel('portal');
    $this->actingAs($this->manager);
    livewire(Billing::class)->assertSee('Use your company code as the reference.')->assertSee('Pay Kent')
        ->assertSee('Kent, 0917 000 1111')->assertSee('storage/payment-qr/gcash.png')->assertSee('1234 5678 90');
});

it('emails everything a company owes in one go, with the bills attached', function () {
    ($this->project)([['amount' => 1000, 'due_on' => '2026-12-01'], ['amount' => 2000, 'due_on' => '2027-01-15']]);
    $this->actingAs($this->admin);

    livewire(TransactionsRelationManager::class, ['ownerRecord' => $this->telco, 'pageClass' => ViewTelco::class])
        ->callTableAction('emailDues')->assertHasNoTableActionErrors()->assertNotified('Sent');

    Notification::assertSentTo($this->manager, DuesNotice::class, function (DuesNotice $notice) {
        $mail = $notice->toMail($this->manager);

        return str_contains($mail->subject, '₱3,000.00, ₱1,000.00 overdue') && count($mail->rawAttachments) === 2
            && str_contains($mail->viewData['body'], 'was due Dec 1, 2026');
    });
});

it('shows on a bill each payment that went to it, and what else they owe', function () {
    config(['support.billing.business_address' => "12 Osmeña Blvd\nCebu City", 'support.billing.business_tin' => '123-456-789-00000']);
    $this->telco->update(['billing_address' => 'Mandaue City', 'tin' => '987-654-321-00000']);
    $project = ($this->project)([['amount' => 1000, 'due_on' => '2026-12-01'], ['amount' => 2000, 'due_on' => '2027-01-15']]);
    $first = $project->stages()->first();
    $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => 400, 'occurred_on' => '2026-12-03', 'method' => 'gcash', 'reference' => 'GC-77'], $this->admin);
    $payment = ($this->pay)(100);

    expect(collect(($this->account)()['applied'][$first->id])->map(fn ($part) => [$part['credit']->reference, $part['amount']])->all())->toBe([['GC-77', 40000], [null, 10000]]);

    $html = view('reports.bill', app(Bills::class)->billData($first))->render();
    expect($html)->toContain('12 Osmeña Blvd')->toContain('TIN 123-456-789-00000')->toContain('Mandaue City')->toContain('TIN 987-654-321-00000')
        ->toContain('Ref. GC-77')->toContain($payment->receiptNumber())
        ->toContain('-₱400.00')->toContain('-₱100.00')->toContain('₱500.00')
        ->toContain('Your other unpaid bills')->toContain('Total you owe, this bill included')->toContain('₱2,500.00');
});

it('emails a receipt when we confirm a payment, unless told not to', function () {
    ($this->project)([['amount' => 1000, 'due_on' => '2026-12-01']]);
    $payment = ($this->pay)(1000);

    Notification::assertSentTo($this->manager, ReceiptNotice::class, function (ReceiptNotice $notice) use ($payment) {
        $mail = $notice->toMail($this->manager);

        return str_contains($mail->subject, "Acknowledgement Receipt {$payment->receiptNumber()}: ₱1,000.00 received")
            && str_contains($mail->viewData['body'], 'Your account is fully paid.') && count($mail->rawAttachments) === 1;
    });
    Notification::assertSentTo(new AnonymousNotifiable, ReceiptNotice::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'accounting@bits.test');
    expect($payment->fresh()->receipt_sent_at)->not->toBeNull();

    $quiet = $this->ledger->record($this->telco, TransactionType::Payment, ['amount' => 50, 'occurred_on' => '2026-12-08', 'method' => 'cash', 'email_receipt' => false], $this->admin);
    Notification::assertSentTimes(ReceiptNotice::class, 2);
    expect($quiet->fresh()->receipt_sent_at)->toBeNull();
});

it('writes the receipt with the amount in words and the bills it paid', function () {
    $project = ($this->project)([['amount' => 1000, 'due_on' => '2026-12-01'], ['amount' => 2000, 'due_on' => '2027-01-15']]);
    $payment = ($this->pay)(1500);

    $html = view('reports.receipt', app(Bills::class)->receiptData($payment))->render();
    expect(Ledger::inWords(10000000))->toBe('One Hundred Thousand Pesos Only')->and(Ledger::inWords(150050))->toBe('One Thousand Five Hundred Pesos and 50/100')
        ->and($html)->toContain('ACKNOWLEDGEMENT RECEIPT')->toContain('One Thousand Five Hundred Pesos Only')
        ->toContain($project->stages()->first()->billNumber())->toContain('Paid in full')->toContain('You still owe in all')->toContain('₱1,500.00');

    $this->actingAs($this->manager)->get(route('receipts.pdf', $payment))->assertOk()->assertHeader('content-type', 'application/pdf');
    $this->actingAs(User::factory()->forTelco(Telco::factory()->create(['show_billing' => true]), Role::TelcoManager)->create())->get(route('receipts.pdf', $payment))->assertNotFound();
});

it('sums up what is overdue, coming up and waiting to be checked', function () {
    ($this->project)([
        ['label' => 'Downpayment', 'amount' => 1000, 'due_on' => '2026-08-01'],
        ['label' => 'Second', 'amount' => 2000, 'due_on' => '2026-11-20'],
        ['label' => 'Third', 'amount' => 3000, 'due_on' => '2026-12-20'],
        ['label' => 'Last', 'amount' => 4000, 'due_on' => '2027-03-01'],
    ]);
    ($this->pay)(400);
    $this->ledger->submitProof($this->telco, ['amount' => 500, 'paid_on' => '2026-12-08', 'method' => 'gcash', 'reference' => 'GC-9', 'proof_path' => 'payment-proofs/r.jpg'], $this->manager);
    $this->actingAs($this->admin);

    $summary = livewire(Payments::class)->instance()->summary();
    expect($summary['owed'])->toBe(960000)
        ->and($summary['overdue']->pluck('left')->all())->toBe([60000, 200000])
        ->and($summary['soon']->pluck('left')->all())->toBe([300000])
        ->and($summary['later'])->toBe(400000)
        ->and($summary['aging'])->toBe(['1 to 30 days late' => 200000, '31 to 60' => 0, '61 to 90' => 0, 'Over 90' => 60000]);

    livewire(Payments::class)->assertSeeInOrder(['Proof to check', '1', '₱500.00 sent in the portal'])
        ->assertSee('Proof waiting to be checked')->assertSee('GC-9')->assertSee('129 days late')->assertSee('in 12 days');
});
