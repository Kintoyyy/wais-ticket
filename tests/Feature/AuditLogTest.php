<?php

use App\Enums\Role;
use App\Enums\TransactionType;
use App\Filament\Admin\Resources\AuditLogResource\Pages\ListAuditLogs;
use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Telco;
use App\Models\User;
use App\Services\Billing\Ledger;
use App\Services\Support\Settings;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    Notification::fake();
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create(['name' => 'Bits Fiber']);
    $this->admin = User::factory()->role(Role::Admin)->create(['name' => 'Kent']);
});

it('records who changed what, before and after, and never secrets', function () {
    $this->actingAs($this->admin);
    $this->telco->update(['name' => 'Bits Fiber OPC', 'asn' => '64512']);
    $this->admin->update(['password' => 'a-new-password-123']);
    app(Settings::class)->save(['support.audit.keep_days' => 400, 'services.ai.key' => 'sk-secret'], $this->admin);

    $change = AuditLog::where(['action' => 'updated', 'subject_type' => 'Telco'])->sole();
    expect($change)->user_name->toBe('Kent')->telco_id->toBe($this->telco->id)->subject_label->toBe('Bits Fiber OPC')
        ->changes->toBe(['name' => ['old' => 'Bits Fiber', 'new' => 'Bits Fiber OPC'], 'asn' => ['old' => null, 'new' => '64512']])
        ->and(AuditLog::where(['action' => 'updated', 'subject_type' => 'User'])->sole()->changes)->toBe(['password' => ['old' => '(hidden)', 'new' => '(hidden)']])
        ->and(AuditLog::where('subject_label', 'support.audit.keep_days')->sole()->changes['value'])->toBe(400)
        ->and(AuditLog::where('subject_label', 'services.ai.key')->sole()->changes['value'])->toBe('(hidden)')
        ->and(AuditLog::pluck('changes')->toJson())->not->toContain('sk-secret')->not->toContain('a-new-password');
});

it('records sign-ins, failed ones too', function () {
    $this->post('/admin/login')->assertStatus(405);
    auth()->attempt(['email' => $this->admin->email, 'password' => 'wrong']);
    auth()->attempt(['email' => $this->admin->email, 'password' => 'password']);
    auth()->logout();

    expect(AuditLog::where('action', 'like', 'sign%')->orderBy('id')->pluck('action')->all())->toBe(['sign-in failed', 'signed in', 'signed out'])
        ->and(AuditLog::firstWhere('action', 'sign-in failed')->user_id)->toBeNull();
});

it('leaves out background syncs but keeps what people change on the same records', function () {
    $before = AuditLog::count();
    $asset = Asset::create(['telco_id' => $this->telco->id, 'name' => 'core-router']);
    $asset->update(['is_up' => false]);
    expect(AuditLog::count())->toBe($before);

    $this->actingAs($this->admin);
    $asset->update(['notes' => 'Reboot only after 10 PM']);
    expect(AuditLog::where('subject_type', 'Asset')->sole())->action->toBe('updated')->changes->toBe(['notes' => ['old' => null, 'new' => 'Reboot only after 10 PM']]);
});

it('lists everything deleted with a company\'s billing', function () {
    $ledger = app(Ledger::class);
    $ledger->record($this->telco, TransactionType::Charge, ['amount' => 680000, 'occurred_on' => now()->toDateString(), 'due_on' => now()->addMonth()->toDateString(), 'note' => 'Server revamp'], $this->admin);
    $ledger->deleteAllBilling($this->telco, $this->admin);

    $entry = AuditLog::where('action', 'deleted billing')->sole();
    expect($entry)->subject_label->toBe('All billing')->telco_id->toBe($this->telco->id)->user_name->toBe('Kent')
        ->and($entry->changes['entries'][0])->toContain('charge ₱680,000.00')->toContain('Server revamp');
});

it('shows the log to admins only, and nobody can change it', function () {
    $this->actingAs($this->admin);
    $this->telco->update(['name' => 'Renamed']);

    livewire(ListAuditLogs::class)->assertCanSeeTableRecords(AuditLog::all())->assertSee('Renamed')->assertSee('Changed name')
        ->mountTableAction('details', AuditLog::first())->assertSee('Bits Fiber');
    expect(fn () => AuditLog::first()->update(['action' => 'nothing']))->toThrow(LogicException::class);

    $this->actingAs(User::factory()->role(Role::Supervisor)->create())->get('/admin/audit-log')->assertForbidden();
});

it('forgets entries older than the setting', function () {
    config(['support.audit.keep_days' => 60]);
    $old = AuditLog::create(['action' => 'updated', 'created_at' => now()->subDays(61)]);
    $recent = AuditLog::create(['action' => 'updated', 'created_at' => now()->subDays(59)]);

    $this->artisan('model:prune', ['--model' => [AuditLog::class]])->assertSuccessful();
    expect(AuditLog::find($old->id))->toBeNull()->and(AuditLog::find($recent->id))->not->toBeNull();
});
