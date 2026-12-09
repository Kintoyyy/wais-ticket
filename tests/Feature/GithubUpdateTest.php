<?php

use App\Enums\Role;
use App\Models\User;
use App\Notifications\StaffAlert;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->note = sys_get_temp_dir().'/wais-note-'.bin2hex(random_bytes(6));
    config(['services.github.webhook_secret' => 'a-secret', 'services.github.note' => $this->note, 'app.require_staff_mfa' => false]);

    $this->webhook = function (string $event = 'push', string $signedWith = 'a-secret'): TestResponse {
        $body = '{"ref":"refs/heads/main"}';

        return $this->call('POST', '/github/webhook', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_GITHUB_EVENT' => $event,
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $signedWith),
        ], content: $body);
    };
});

afterEach(fn () => File::delete($this->note));

it('asks the server to update after a push', function () {
    ($this->webhook)()->assertAccepted()->assertCookieMissing(config('session.cookie'));

    expect($this->note)->toBeFile();
});

it('ignores everything else', function (string $event, string $signedWith, ?string $secret, int $status) {
    config(['services.github.webhook_secret' => $secret]);
    ($this->webhook)($event, $signedWith)->assertStatus($status);

    expect($this->note)->not->toBeFile();
})->with([
    'the test GitHub sends first' => ['ping', 'a-secret', 'a-secret', 200],
    'a wrong signature' => ['push', 'a-guess', 'a-secret', 403],
    'not set up' => ['push', '', '', 404],
]);

it('refuses a push with no signature', function () {
    $this->postJson('/github/webhook', ['ref' => 'refs/heads/main'], ['X-GitHub-Event' => 'push'])->assertForbidden();

    expect($this->note)->not->toBeFile();
});

it('shows how the last update went', function () {
    Notification::fake();
    $admin = User::factory()->role(Role::Admin)->create();
    $this->actingAs($admin);

    $this->artisan('updates:report', ['result' => 'done', 'version' => 'abc1234'])->assertSuccessful();
    $this->get('/admin/settings/system-check')->assertSee('version abc1234');
    Notification::assertNothingSent();

    $this->artisan('updates:report', ['result' => 'failed'])->assertSuccessful();
    $this->get('/admin/settings/system-check')->assertSee('The newest version could not be installed');
    Notification::assertSentTo($admin, StaffAlert::class);
});

it('notices when the server is not installing updates', function () {
    $this->actingAs(User::factory()->role(Role::Admin)->create());
    ($this->webhook)();
    $this->get('/admin/settings/system-check')->assertDontSee('installing it');

    $this->travel(31)->minutes();
    $this->get('/admin/settings/system-check')->assertSee('installing it');
});
