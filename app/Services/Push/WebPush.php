<?php

namespace App\Services\Push;

use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use RuntimeException;

/**
 * Wakes up someone's browser or phone. The push itself carries nothing: the device then asks us
 * what happened, so ticket details never pass through Google, Apple or Mozilla.
 */
class WebPush
{
    /** Only real push services, so a made-up address can't make our server call somewhere else. */
    private const HOSTS = ['fcm.googleapis.com', 'jmt17.google.com', 'push.services.mozilla.com', 'notify.windows.com', 'push.apple.com'];

    public static function accepts(string $endpoint): bool
    {
        $url = parse_url($endpoint);
        $host = strtolower($url['host'] ?? '');

        return strlen($endpoint) <= 2000 && ($url['scheme'] ?? '') === 'https' && ! isset($url['user']) && ! isset($url['port'])
            && collect(self::HOSTS)->contains(fn (string $allowed) => $host === $allowed || str_ends_with($host, ".{$allowed}"));
    }

    public function subscribe(User $user, string $endpoint): void
    {
        if (self::accepts($endpoint)) {
            PushSubscription::updateOrCreate(['endpoint_hash' => hash('sha256', $endpoint)], ['user_id' => $user->id, 'endpoint' => $endpoint]);
        }
    }

    public function unsubscribe(User $user, string $endpoint): void
    {
        PushSubscription::where(['user_id' => $user->id, 'endpoint_hash' => hash('sha256', $endpoint)])->delete();
    }

    public function send(PushSubscription $subscription): void
    {
        try {
            $response = Http::timeout(10)->withOptions(['allow_redirects' => false])
                ->withHeaders(['TTL' => '86400', 'Urgency' => 'high', 'Authorization' => "vapid t={$this->token($subscription->endpoint)}, k={$this->publicKey()}"])
                ->withBody('', 'application/octet-stream')
                ->post($subscription->endpoint);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach the push service.');
        }

        // They cleared their browser or turned alerts off, or our key changed since they signed up.
        if (in_array($response->status(), [403, 404, 410], true)) {
            $subscription->delete();

            return;
        }

        if (! $response->successful()) {
            throw new RuntimeException("The push service refused the alert (HTTP {$response->status()}).");
        }
    }

    /** What browsers use to check that alerts really come from us. */
    public function publicKey(): string
    {
        $point = openssl_pkey_get_details($this->key())['ec'];

        return self::encode("\x04".str_pad($point['x'], 32, "\0", STR_PAD_LEFT).str_pad($point['y'], 32, "\0", STR_PAD_LEFT));
    }

    private function token(string $endpoint): string
    {
        $url = parse_url($endpoint);
        $site = config('app.url');
        $unsigned = self::encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])).'.'.self::encode(json_encode([
            'aud' => "{$url['scheme']}://{$url['host']}", 'exp' => now()->addHours(12)->timestamp,
            'sub' => str_starts_with($site, 'https://') ? $site : 'https://localhost',
        ], JSON_UNESCAPED_SLASHES));

        openssl_sign($unsigned, $signature, $this->key(), OPENSSL_ALGO_SHA256);

        return $unsigned.'.'.self::encode(self::rawSignature($signature));
    }

    /** Made on first use and kept, because a new one would switch off everyone's alerts. */
    private function key(): OpenSSLAsymmetricKey
    {
        $path = config('support.push_key');

        if (! is_file($path)) {
            Cache::lock('push-key', 10)->block(5, function () use ($path): void {
                clearstatcache(true, $path);

                if (! is_file($path)) {
                    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
                    openssl_pkey_export($key, $pem);
                    touch($path);
                    chmod($path, 0600);
                    File::put($path, $pem);
                }
            });
        }

        return openssl_pkey_get_private(File::get($path)) ?: throw new RuntimeException('The push key could not be read.');
    }

    /** OpenSSL wraps the two 32-byte halves in DER; push services want them bare. */
    private static function rawSignature(string $der): string
    {
        $offset = 2;
        $halves = '';

        foreach ([0, 1] as $half) {
            $length = ord($der[$offset + 1]);
            $halves .= str_pad(ltrim(substr($der, $offset + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $halves;
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
