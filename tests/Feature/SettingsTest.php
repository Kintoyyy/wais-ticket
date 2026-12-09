<?php

use App\Enums\Role;
use App\Enums\TicketSource;
use App\Enums\TicketStatus;
use App\Filament\Admin\Pages\Settings\AiSettings;
use App\Filament\Admin\Pages\Settings\BackupSettings;
use App\Filament\Admin\Pages\Settings\EmailSettings;
use App\Filament\Admin\Pages\Settings\GeneralSettings;
use App\Filament\Admin\Pages\Settings\SecuritySettings;
use App\Filament\Admin\Pages\Settings\TelegramSettings;
use App\Filament\Admin\Pages\Settings\TicketRules;
use App\Models\IssueType;
use App\Models\LibrenmsConnection;
use App\Models\Setting;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\CompanyTicketUpdate;
use App\Notifications\StaffAlert;
use App\Services\Ai\Assistant;
use App\Services\Support\Settings;
use App\Services\Support\SlaClock;
use App\Services\Tickets\TicketService;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false]);
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->role(Role::Admin)->create();
    $this->actingAs($this->admin);
    $this->set = fn (array $values) => app(Settings::class)->save($values, $this->admin);
});

it('opens every settings page for admins only', function (string $page) {
    LibrenmsConnection::create(['telco_id' => Telco::factory()->create()->id, 'base_url' => 'https://nms.example.com', 'api_token' => 'x']);
    $this->get("/admin/settings/{$page}")->assertOk();

    foreach ([Role::Supervisor, Role::Agent] as $role) {
        $this->actingAs(User::factory()->role($role)->create())->get("/admin/settings/{$page}")->assertForbidden();
    }
})->with(['general', 'email', 'ai', 'telegram', 'pager', 'ticket-rules', 'security', 'backups', 'connections', 'system-check']);

it('takes everyone to a settings page they may see', function (Role $role, string $page) {
    $this->actingAs(User::factory()->role($role)->create())->get('/admin/settings')->assertRedirect("/admin/settings/{$page}");
})->with([[Role::Admin, 'general'], [Role::Agent, 'issue-types']]);

it('saves only what was changed, and who changed it', function () {
    livewire(GeneralSettings::class)->assertFormSet(['app.name' => config('app.name'), 'support.monthly_reports' => true])
        ->fillForm(['app.name' => 'Acme Support'])->call('save')->assertHasNoFormErrors();

    expect(Setting::sole())->key->toBe('app.name')->value->toBe('Acme Support')->user_id->toBe($this->admin->id)
        ->and(config('app.name'))->toBe('Acme Support');
    $this->get('/admin/settings/general')->assertSee("Last changed by {$this->admin->name}");
});

it('changes nothing for people who are not admins, or outside the list', function () {
    ($this->set)(['app.key' => 'stolen', 'database.default' => 'x']);
    expect(Setting::count())->toBe(0);

    app(Settings::class)->save(['app.name' => 'x'], User::factory()->role(Role::Supervisor)->create());
})->throws(AuthorizationException::class);

it('stops saving once someone is no longer an admin', function () {
    $page = livewire(GeneralSettings::class)->fillForm(['app.name' => 'x']);
    $this->admin->forceFill(['role' => Role::Agent])->save();
    $page->call('save')->assertStatus(403);

    expect(Setting::count())->toBe(0);
});

it('encrypts what it saves and never shows secrets again', function () {
    livewire(AiSettings::class)->fillForm(['services.ai.enabled' => true, 'services.ai.key' => 'sk-very-secret'])->call('save')->assertHasNoFormErrors()
        ->assertDontSee('sk-very-secret')->assertFormSet(['services.ai.key' => null]);

    expect(config('services.ai.key'))->toBe('sk-very-secret')
        ->and(DB::table('settings')->pluck('value')->implode(' '))->not->toContain('sk-very-secret');
    $this->get('/admin/settings/ai')->assertDontSee('sk-very-secret')->assertSee('Saved. Type here to replace it.');

    // Saving again without typing it keeps it.
    livewire(AiSettings::class)->call('save')->assertHasNoFormErrors();
    expect(config('services.ai.key'))->toBe('sk-very-secret');

    livewire(AiSettings::class)->callAction(TestAction::make('remove')->schemaComponent('services.ai.key'));
    expect(config('services.ai.key'))->toBeNull();
});

it('does not turn AI on without a key', function () {
    livewire(AiSettings::class)->fillForm(['services.ai.enabled' => true])->call('save')->assertHasFormErrors(['services.ai.key' => 'required']);
});

it('tests the AI key', function (int $status, string $title) {
    Http::fake(['openrouter.ai/*' => Http::response([], $status)]);

    livewire(AiSettings::class)->fillForm(['services.ai.enabled' => true, 'services.ai.key' => 'sk', 'services.ai.model' => 'google/gemini-3.1-flash-lite'])
        ->callAction(TestAction::make('test')->schemaComponent(schema: 'content'))->assertNotified($title);

    Http::assertSent(fn ($request) => $request['model'] === 'google/gemini-3.1-flash-lite' && $request->hasHeader('Authorization', 'Bearer sk'));
})->with([[200, 'The key works'], [401, 'The test failed']]);

it('sets up sending email', function () {
    livewire(EmailSettings::class)->assertFormSet(['mail.default' => 'log'])
        ->fillForm(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => ''])->call('save')->assertHasFormErrors(['mail.mailers.smtp.host' => 'required'])
        ->fillForm(['mail.mailers.smtp.host' => 'mail.example.com', 'mail.mailers.smtp.port' => 587, 'mail.mailers.smtp.username' => 'me', 'mail.mailers.smtp.password' => 'pw', 'mail.from.address' => 'help@example.com'])
        ->call('save')->assertHasNoFormErrors()->assertFormSet(['mail.default' => 'smtp']);

    expect(config('mail.default'))->toBe('smtp')->and(config('mail.mailers.smtp'))->host->toBe('mail.example.com')->password->toBe('pw');

    livewire(EmailSettings::class)->fillForm(['mail.default' => 'log'])->call('save')->assertHasNoFormErrors();
    expect(config('mail.default'))->toBe('log')->and(config('mail.mailers.smtp.password'))->toBe('pw');
});

it('sends with Resend', function () {
    livewire(EmailSettings::class)->fillForm(['mail.default' => 'resend', 'mail.from.address' => 'help@example.com'])->call('save')->assertHasFormErrors(['mail.mailers.resend.password' => 'required'])
        ->fillForm(['mail.mailers.resend.password' => 're_secret'])->call('save')->assertHasNoFormErrors()->assertDontSee('re_secret');

    $transport = Mail::mailer()->getSymfonyTransport();
    expect((string) $transport)->toBe('smtps://smtp.resend.com:2465')->and($transport->getPassword())->toBe('re_secret');
});

it('asks for the key again when the AI service changes', function () {
    ($this->set)(['services.ai.enabled' => true, 'services.ai.key' => 'sk']);

    livewire(AiSettings::class)->fillForm(['services.ai.base_url' => Assistant::GEMINI])->assertFormSet(['services.ai.model' => 'gemini-3.1-flash-lite'])
        ->call('save')->assertHasFormErrors(['services.ai.key' => 'required'])
        ->fillForm(['services.ai.key' => 'g'])->call('save')->assertHasNoFormErrors();

    expect(config('services.ai'))->key->toBe('g')->base_url->toBe(Assistant::GEMINI);
});

it('never sends a saved password to a different server', function () {
    ($this->set)(['imap.mailboxes.default.host' => 'imap.example.com', 'imap.mailboxes.default.username' => 'me', 'imap.mailboxes.default.password' => 'pw']);

    livewire(EmailSettings::class)->fillForm(['imap.mailboxes.default.host' => 'imap.evil.example'])->call('save')->assertHasFormErrors(['imap.mailboxes.default.password' => 'required']);
    livewire(EmailSettings::class)->fillForm(['imap.mailboxes.default.host' => ''])->call('save')->assertHasNoFormErrors();
    expect(config('imap.mailboxes.default.host'))->toBeNull();
});

it('gives background workers the newest settings', function () {
    $before = app('mail.manager')->mailer('array');
    DB::table('settings')->insert(['key' => 'mail.from.name', 'value' => encrypt('"Acme"', false), 'created_at' => now(), 'updated_at' => now()]);

    event(new JobProcessing('database', Mockery::mock(Job::class)->shouldIgnoreMissing()));

    expect(config('mail.from.name'))->toBe('Acme')->and(app('mail.manager')->mailer('array'))->not->toBe($before);
});

it('carries on when saved settings cannot be read', function () {
    DB::table('settings')->insert(['key' => 'app.name', 'value' => 'saved with another APP_KEY', 'created_at' => now(), 'updated_at' => now()]);
    app(Settings::class)->apply();

    expect(app(Settings::class)->unreadable())->toBe(['app.name']);
    $this->get('/admin/settings/system-check')->assertSee('APP_KEY changed');

    ($this->set)(['app.name' => 'Entered again']);
    expect(config('app.name'))->toBe('Entered again')->and(app(Settings::class)->unreadable())->toBe([]);
});

it('checks what is entered', function (string $page, array $data) {
    livewire($page)->fillForm($data)->call('save')->assertHasFormErrors(array_keys($data));
    expect(Setting::count())->toBe(0);
})->with([
    [GeneralSettings::class, ['app.display_timezone' => 'Mars/Base']],
    [TicketRules::class, ['support.tickets.auto_close_days' => -1]],
    [TicketRules::class, ['support.business.days' => []]],
    [TicketRules::class, ['support.business.end' => '07:00']],
    [SecuritySettings::class, ['support.passwords.min' => 4]],
    [BackupSettings::class, ['support.backup.at' => 'noon']],
    [BackupSettings::class, ['support.backup.password' => 'short']],
    [TelegramSettings::class, ['services.telegram.bot_token' => '../../x']],
]);

it('works out due times again when working hours change', function () {
    $ticket = Ticket::factory()->create();
    $this->mock(SlaClock::class)->shouldReceive('refresh')->once();

    livewire(TicketRules::class)->fillForm(['support.business.days' => ['6', '1'], 'support.business.start' => '09:00'])->call('save')->assertHasNoFormErrors();

    expect(config('support.business'))->days->toBe([1, 6])->start->toBe('09:00');
});

it('counts only the chosen working hours', function () {
    ($this->set)(['support.business.days' => [6], 'support.business.start' => '10:00', 'support.business.end' => '12:00']);
    $friday = CarbonImmutable::parse('2026-12-11 09:00', 'Asia/Manila');

    expect(app(SlaClock::class)->add($friday, 3600, true)->timezone('Asia/Manila')->toDateTimeString())->toBe('2026-12-12 11:00:00');
});

it('follows the ticket rules', function () {
    Notification::fake();
    $issue = IssueType::create(['name' => 'MikroTik', 'slug' => 'mikrotik', 'default_assignee_id' => User::factory()->create()->id]);
    $telco = Telco::factory()->create();
    $create = fn () => app(TicketService::class)->create(['telco_id' => $telco->id, 'issue_type_id' => $issue->id, 'subject' => 'a', 'description' => 'b'], TicketSource::Phone, $this->admin);

    expect($create()->assignee_id)->not->toBeNull();
    ($this->set)(['support.tickets.auto_assign' => false, 'support.tickets.auto_close_days' => 0]);
    $ticket = $create();
    expect($ticket->assignee_id)->toBeNull();

    app(TicketService::class)->changeStatus($ticket, TicketStatus::Resolved, $this->admin);
    $this->travel(100)->days();
    $this->artisan('tickets:auto-close');
    expect($ticket->fresh()->status)->toBe(TicketStatus::Resolved);

    ($this->set)(['support.tickets.auto_close_days' => 99]);
    $this->artisan('tickets:auto-close');
    expect($ticket->fresh()->status)->toBe(TicketStatus::Closed);
});

it('emails people only when that is on', function () {
    $telco = Telco::factory()->create();
    $person = User::factory()->forTelco($telco)->create();
    $update = new CompanyTicketUpdate(Ticket::factory()->for($telco)->create(), 'resolved');
    $alert = new StaffAlert('Down', 'x', urgent: true);

    expect($update->via($person))->toBe(['mail', 'database'])->and($alert->via($this->admin))->toContain('mail');
    ($this->set)(['support.email_companies' => false, 'support.urgent_emails' => false]);
    expect($update->via($person))->toBe(['database'])->and($alert->via($this->admin))->not->toContain('mail');
});

it('requires two-step sign-in when that is on', function () {
    $this->get('/admin/tickets')->assertOk();
    ($this->set)(['app.require_staff_mfa' => true]);
    $this->get('/admin/tickets')->assertRedirectContains('multi-factor-authentication');
});

it('tells the AI the admin\'s extra instructions', function () {
    Http::fake(['*' => Http::response([], 500)]);
    ($this->set)(['services.ai.enabled' => true, 'services.ai.key' => 'sk', 'services.ai.instructions' => 'Write in Filipino.']);

    rescue(fn () => app(Assistant::class)->look(Ticket::factory()->create()), report: false);

    Http::assertSent(fn ($request) => str_contains($request['messages'][0]['content'], 'Write in Filipino.'));
});
