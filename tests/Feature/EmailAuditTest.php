<?php

use App\Enums\Role;
use App\Filament\Admin\Pages\Settings\EmailAudit;
use App\Models\Telco;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

use function Pest\Livewire\livewire;

beforeEach(function () {
    config(['app.require_staff_mfa' => false, 'mail.mailers.resend.password' => 're_test_key']);
    Http::preventStrayRequests();
    Filament::setCurrentPanel('admin');
    $this->admin = User::factory()->role(Role::Admin)->create(['email' => 'kent@wais.test']);
    $this->telco = Telco::factory()->create(['name' => 'Pipol Broadband GMA']);
    $this->client = User::factory()->forTelco($this->telco)->create(['name' => 'Ana Cruz', 'email' => 'ana@pipol.test']);
});

it('lists Resend sent emails, tags clients vs staff, filters them, and previews an email', function () {
    Http::fake([
        'api.resend.com/emails?*' => Http::response([
            'object' => 'list',
            'has_more' => true,
            'data' => [
                [
                    'id' => 'em_client_1',
                    'to' => ['ana@pipol.test'],
                    'from' => 'Wais Consulting <support@wais.test>',
                    'subject' => '[WT-000021] gran-udsw1: Link Down',
                    'last_event' => 'delivered',
                    'created_at' => now()->subMinutes(5)->toIso8601String(),
                ],
                [
                    'id' => 'em_staff_1',
                    'to' => ['kent@wais.test'],
                    'from' => 'Wais Consulting <support@wais.test>',
                    'subject' => '[WT-000023] Cloudflared tunnel down: 1race-bamban',
                    'last_event' => 'bounced',
                    'created_at' => now()->subMinutes(10)->toIso8601String(),
                ],
            ],
        ]),
        'api.resend.com/emails/em_client_1' => Http::response([
            'id' => 'em_client_1',
            'to' => ['ana@pipol.test'],
            'from' => 'Wais Consulting <support@wais.test>',
            'subject' => '[WT-000021] gran-udsw1: Link Down',
            'last_event' => 'delivered',
            'created_at' => now()->subMinutes(5)->toIso8601String(),
            'html' => '<p>We are checking your link now.</p>',
            'text' => 'We are checking your link now.',
        ]),
    ]);

    $this->actingAs($this->admin);

    livewire(EmailAudit::class)
        ->assertSee('ana@pipol.test')
        ->assertSee('Pipol Broadband GMA')
        ->assertSee('kent@wais.test')
        ->assertSee('Delivered')
        ->assertSee('Bounced')
        ->set('audience', 'client')
        ->assertSee('ana@pipol.test')
        ->assertDontSee('kent@wais.test')
        ->call('inspect', 'em_client_1')
        ->assertSee('We are checking your link now.')
        ->call('closeInspector')
        ->assertDontSee('We are checking your link now.');
});

it('paginates older emails using Resend cursors', function () {
    Http::fake(function (Request $request) {
        $after = $request['after'] ?? null;

        return Http::response([
            'object' => 'list',
            'has_more' => $after === null,
            'data' => [[
                'id' => $after ? 'em_page_2' : 'em_page_1',
                'to' => ['ana@pipol.test'],
                'from' => 'support@wais.test',
                'subject' => $after ? 'Older email' : 'Newer email',
                'last_event' => 'delivered',
                'created_at' => now()->toIso8601String(),
            ]],
        ]);
    });

    $this->actingAs($this->admin);

    livewire(EmailAudit::class)
        ->assertSee('Newer email')
        ->call('nextPage')
        ->assertSee('Older email')
        ->call('previousPage')
        ->assertSee('Newer email');

    Http::assertSent(fn (Request $r) => ($r['after'] ?? null) === 'em_page_1');
});

it('allows only admins and prompts to set up Resend when the key is missing', function () {
    config(['mail.mailers.resend.password' => null]);

    $this->actingAs(User::factory()->role(Role::Agent)->create())->get(EmailAudit::getUrl())->assertForbidden();
    $this->actingAs($this->client)->get(EmailAudit::getUrl())->assertForbidden();

    $this->actingAs($this->admin);
    livewire(EmailAudit::class)->assertSee('Add your Resend API key');
});

it('groups ticket emails into chronological threads and loads messages on demand', function () {
    Http::fake([
        'api.resend.com/emails?*' => Http::response([
            'object' => 'list',
            'has_more' => false,
            'data' => [
                [
                    'id' => 'em_25_new',
                    'to' => ['ana@pipol.test'],
                    'from' => 'Kent Rato <support@wais.test>',
                    'subject' => '[WT-000025] Sky modem on smart olt alternative',
                    'last_event' => 'delivered',
                    'created_at' => now()->subMinutes(5)->toIso8601String(),
                ],
                [
                    'id' => 'em_25_old',
                    'to' => ['ana@pipol.test'],
                    'from' => 'Kent Rato <support@wais.test>',
                    'subject' => '[WT-000025] Sky modem on smart olt alternative',
                    'last_event' => 'bounced',
                    'created_at' => now()->subMinutes(20)->toIso8601String(),
                ],
                [
                    'id' => 'em_other',
                    'to' => ['kent@wais.test'],
                    'from' => 'Wais Consulting <support@wais.test>',
                    'subject' => 'Morning briefing',
                    'last_event' => 'delivered',
                    'created_at' => now()->subMinutes(30)->toIso8601String(),
                ],
            ],
        ]),
        'api.resend.com/emails/em_25_new' => Http::response([
            'id' => 'em_25_new',
            'to' => ['ana@pipol.test'],
            'from' => 'Kent Rato <support@wais.test>',
            'subject' => '[WT-000025] Sky modem on smart olt alternative',
            'last_event' => 'delivered',
            'created_at' => now()->subMinutes(5)->toIso8601String(),
            'html' => '<p>Latest reply body</p>',
            'text' => 'Latest reply body',
        ]),
        'api.resend.com/emails/em_25_old' => Http::response([
            'id' => 'em_25_old',
            'to' => ['ana@pipol.test'],
            'from' => 'Kent Rato <support@wais.test>',
            'subject' => '[WT-000025] Sky modem on smart olt alternative',
            'last_event' => 'bounced',
            'created_at' => now()->subMinutes(20)->toIso8601String(),
            'html' => '<p>Earlier reply body</p>',
            'text' => 'Earlier reply body',
        ]),
    ]);

    $this->actingAs($this->admin);

    $component = livewire(EmailAudit::class)
        ->assertSee('2 threads · 3 emails')
        ->assertSee('Bounced')
        ->call('openThread', 'ticket:WT-000025')
        ->assertSee('2 emails')
        ->assertSee('Latest reply body')
        ->assertDontSee('Earlier reply body')
        ->call('toggleEmail', 'em_25_old')
        ->assertSee('Earlier reply body')
        ->call('collapseThread')
        ->assertSee('Latest reply body')
        ->assertDontSee('Earlier reply body');

    expect($component->instance()->threads())->toHaveCount(2);
});
