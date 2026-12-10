<?php

use App\Enums\Role;
use App\Enums\TicketSource;
use App\Filament\Admin\Pages\Settings\PagerSettings;
use App\Filament\Admin\Resources\TicketResource;
use App\Filament\Auth\StaffProfile;
use App\Models\OnCallShift;
use App\Models\PagerCall;
use App\Models\Telco;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\PageAlert;
use App\Services\Pager\Semaphore;
use App\Services\Tickets\TicketService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->freezeSecond();
    config([
        'support.pager.enabled' => true, 'support.pager.escalate_minutes' => 60, 'app.require_staff_mfa' => false,
        'services.telegram.bot_token' => '123:abc', 'services.semaphore.key' => 'sem-key', 'services.semaphore.sender' => 'WAIS',
        'support.pager.steps' => [['channel' => 'web', 'wait' => 0], ['channel' => 'telegram', 'wait' => 2], ['channel' => 'sms', 'wait' => 3]],
    ]);
    Filament::setCurrentPanel('admin');
    $this->telco = Telco::factory()->create(['name' => 'Bayline']);
    $this->client = User::factory()->forTelco($this->telco)->create();
    $this->agent = User::factory()->role(Role::Agent)->create(['telegram_chat_id' => '555', 'phone' => '0917 123 4567']);
    OnCallShift::create(['user_id' => $this->agent->id, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay()]);
    $this->tickets = app(TicketService::class);
    $this->file = fn (): Ticket => $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => 'All down', 'description' => 'x', 'severity' => 's1'], TicketSource::Portal, $this->client)->fresh();
    $this->minutes = function (int $minutes): void {
        foreach (range(1, $minutes) as $i) {
            $this->travel(1)->minutes();
            $this->artisan('tickets:ring')->assertSuccessful();
        }
    };

    $this->texts = [];
    Http::fake([
        'api.semaphore.co/*' => function (Request $request) {
            $this->texts[] = $request->data();

            return Http::response([['message_id' => 1, 'status' => 'Pending']]);
        },
        'api.telegram.org/*' => Http::response(['ok' => true]),
    ]);
});

it('reaches the on-call person one way after another, in the order set', function () {
    Notification::fake();
    $ticket = ($this->file)();
    $sent = fn (string $channel) => Notification::sent($this->agent, PageAlert::class, fn (PageAlert $alert) => $alert->channel === $channel)->count();

    expect($sent('web'))->toBe(1)->and($sent('telegram'))->toBe(0);

    ($this->minutes)(2);
    expect($sent('telegram'))->toBe(1)->and($sent('sms'))->toBe(0);

    ($this->minutes)(3);
    expect($sent('sms'))->toBe(1);

    // Each step happens once.
    ($this->minutes)(5);
    expect([$sent('web'), $sent('telegram'), $sent('sms')])->toBe([1, 1, 1])
        ->and($ticket->events()->where('type', 'paged')->get()->pluck('data.how')->all())->toBe(['telegram', 'sms']);
});

it('stops before the next step once someone is on it', function () {
    Notification::fake();
    $ticket = ($this->file)();
    ($this->minutes)(2);
    $this->tickets->acknowledge($ticket->fresh(), $this->agent);

    ($this->minutes)(5);
    Notification::assertNotSentTo($this->agent, PageAlert::class, fn (PageAlert $alert) => $alert->channel === 'sms');
});

it('follows a new order, and skips a way that cannot reach them', function () {
    Notification::fake();
    config(['support.pager.steps' => [['channel' => 'sms', 'wait' => 0], ['channel' => 'telegram', 'wait' => 1], ['channel' => 'email', 'wait' => 1]]]);
    $this->agent->forceFill(['telegram_chat_id' => null])->save();
    ($this->file)();
    Notification::assertSentTo($this->agent, PageAlert::class, fn (PageAlert $alert) => $alert->channel === 'sms');

    // Telegram is skipped, so email comes a minute after it would have.
    ($this->minutes)(2);
    Notification::assertNotSentTo($this->agent, PageAlert::class, fn (PageAlert $alert) => $alert->channel === 'telegram');
    Notification::assertSentTo($this->agent, PageAlert::class, fn (PageAlert $alert) => $alert->channel === 'email');
});

it('texts through Semaphore\'s priority route', function () {
    config(['support.pager.steps' => [['channel' => 'sms', 'wait' => 0]]]);
    $ticket = ($this->file)();

    expect($this->texts)->toHaveCount(1)
        ->and($this->texts[0])->toMatchArray(['apikey' => 'sem-key', 'number' => '639171234567', 'sendername' => 'WAIS'])
        ->and($this->texts[0]['message'])->toContain($ticket->number, 'Bayline', 'All down');
    Http::assertSent(fn (Request $r) => $r->url() === Semaphore::URL.'/priority');
});

it('moves on when a text fails, and keeps the key out of the error', function () {
    config(['support.pager.steps' => [['channel' => 'sms', 'wait' => 0], ['channel' => 'telegram', 'wait' => 1]]]);
    Http::fake(['api.semaphore.co/*' => Http::response(['apikey' => ['The apikey sem-key is invalid.']], 422), 'api.telegram.org/*' => Http::response(['ok' => true])]);
    ($this->file)();
    ($this->minutes)(1);

    $call = PagerCall::where('user_id', $this->agent->id)->sole();
    expect($call->error)->toBeNull()->and($call->steps_done)->toBe(2);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'api.telegram.org'));
});

it('reads Philippine mobile numbers', function (?string $typed, ?string $number) {
    expect(Semaphore::number($typed))->toBe($number);
})->with([
    ['0917 123 4567', '639171234567'],
    ['+63 917-123-4567', '639171234567'],
    ['9171234567', '639171234567'],
    ['(02) 8123 4567', null],
    [null, null],
]);

it('lets admins change the order and test a text', function () {
    $admin = User::factory()->role(Role::Admin)->create(['phone' => '09171234567']);
    $this->actingAs($admin);
    Http::fake(['api.semaphore.co/api/v4/priority' => Http::response([['message_id' => 9, 'status' => 'Queued']]), 'api.semaphore.co/api/v4/account*' => Http::response(['credit_balance' => 480])]);

    livewire(PagerSettings::class)
        ->fillForm(['support.pager.steps' => [['channel' => 'sms', 'wait' => 0], ['channel' => 'web', 'wait' => 4]]])
        ->call('save')->assertHasNoFormErrors();
    expect(config('support.pager.steps'))->toBe([['channel' => 'sms', 'wait' => 0], ['channel' => 'web', 'wait' => 4]]);

    livewire(PagerSettings::class)->fillForm(['support.pager.steps' => [['channel' => 'sms', 'wait' => 0], ['channel' => 'sms', 'wait' => 1]]])
        ->call('save')->assertHasFormErrors();

    livewire(PagerSettings::class)->callAction(TestAction::make('text')->schemaComponent(schema: 'content'))->assertNotified('Sent. Check your phone.');
    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/priority') && $r['number'] === '639171234567');
});

it('lets staff add their own mobile number, and checks it', function () {
    $this->actingAs($this->agent);

    livewire(StaffProfile::class)->fillForm(['phone' => '12345'])->call('save')->assertHasFormErrors(['phone']);
    livewire(StaffProfile::class)->fillForm(['phone' => '0918 765 4321'])->call('save')->assertHasNoFormErrors();
    expect($this->agent->fresh()->phone)->toBe('0918 765 4321');
});

it('keeps every text to one plain part, so it costs 2 credits', function () {
    config(['support.pager.steps' => [['channel' => 'sms', 'wait' => 0]]]);
    $this->tickets->create(['telco_id' => $this->telco->id, 'subject' => str_repeat('Fibre “core” down in Niño area 🔥 [OLT] ', 10), 'description' => 'x', 'severity' => 's1'], TicketSource::Portal, $this->client);

    $text = $this->texts[0]['message'];
    expect(strlen($text))->toBeLessThanOrEqual(160)
        ->and($text)->toMatch('/^[\x20-\x7E]+$/')->not->toMatch('/[\[\]{}~|\\\\^`]/')
        ->and($text)->toContain('Bayline', '"core"', 'Nino')
        ->and($text)->toEndWith(TicketResource::getUrl('view', ['record' => Ticket::sole()]));
});
