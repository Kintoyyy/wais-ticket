<?php

namespace App\Services\Cloudflare;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Reads our Cloudflare account: domains, their DNS records, and cloudflared tunnels with their routes.
 * Only ever sends GET requests, so it changes nothing there.
 */
class CloudflareClient
{
    private const BASE = 'https://api.cloudflare.com/client/v4';

    public static function enabled(): bool
    {
        return filled(config('services.cloudflare.token'));
    }

    /** The account set in Settings, or the only one the token can see. */
    public function accountId(): string
    {
        if (filled($id = config('services.cloudflare.account_id'))) {
            return $id;
        }

        $accounts = $this->all('accounts');

        if (count($accounts) !== 1) {
            throw new CloudflareException(count($accounts) ? 'The token sees more than one account. Enter the account ID in Settings.' : 'The token sees no account. Give it access to one.');
        }

        Cache::forever('cloudflare.account_id', $accounts[0]['id']);

        return $accounts[0]['id'];
    }

    /** @return list<array<string, mixed>> */
    public function zones(string $accountId): array
    {
        return $this->all('zones', ['account.id' => $accountId], 50);
    }

    /** @return list<array<string, mixed>> */
    public function dnsRecords(string $zoneId): array
    {
        return $this->all("zones/{$zoneId}/dns_records", [], 500);
    }

    /** @return list<array<string, mixed>> */
    public function tunnels(string $accountId): array
    {
        return $this->all("accounts/{$accountId}/cfd_tunnel", ['is_deleted' => 'false'], 100);
    }

    /**
     * A tunnel's routes, when they are set in Cloudflare rather than in its own config file.
     *
     * @return list<array{hostname?: string, service?: string, path?: string}>
     */
    public function routes(string $accountId, string $tunnelId): array
    {
        return $this->get("accounts/{$accountId}/cfd_tunnel/{$tunnelId}/configurations")['result']['config']['ingress'] ?? [];
    }

    /**
     * Every page of a list.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    private function all(string $path, array $query = [], int $perPage = 50): array
    {
        $items = [];

        for ($page = 1; $page <= 200; $page++) {
            $body = $this->get($path, [...$query, 'page' => $page, 'per_page' => $perPage]);
            array_push($items, ...($body['result'] ?? []));

            if ($page >= (int) ($body['result_info']['total_pages'] ?? 1) || count($body['result'] ?? []) === 0) {
                break;
            }
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        if (! self::enabled()) {
            throw new CloudflareException('Cloudflare is not set up.');
        }

        try {
            $response = Http::withToken((string) config('services.cloudflare.token'))->acceptJson()->connectTimeout(5)->timeout(20)
                ->withOptions(['allow_redirects' => false])->get(self::BASE.'/'.$path, $query);
        } catch (ConnectionException) {
            throw new CloudflareException('Could not reach Cloudflare.');
        }

        if (! $response->successful() || $response->json('success') === false) {
            throw new CloudflareException(match ($response->status()) {
                400, 401 => 'Cloudflare refused the token. Check it in Settings.',
                403 => 'The token is missing a permission for this. See the list in Settings.',
                429 => 'Cloudflare says to slow down. It tries again later.',
                default => 'Cloudflare answered with HTTP '.$response->status().'.',
            }, $response->status());
        }

        return (array) $response->json();
    }
}
