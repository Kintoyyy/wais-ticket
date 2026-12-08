<?php

namespace App\Services\Tools;

use App\Models\ToolConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/** Reads one of a company's tools. Only ever sends GET requests. */
abstract class ToolClient
{
    public function __construct(protected ToolConnection $connection) {}

    /** Throws when the tool can't be used. */
    abstract public function test(): void;

    abstract protected function signIn(PendingRequest $request): PendingRequest;

    /** @param array<string, mixed> $query */
    protected function get(string $path, array $query = []): mixed
    {
        $base = rtrim($this->connection->base_url, '/');

        if (! str_starts_with($base, 'https://') && ! ($this->connection->allow_insecure && str_starts_with($base, 'http://'))) {
            throw new ToolException('The address must start with https, unless an insecure connection is allowed.');
        }

        $request = Http::acceptJson()->connectTimeout(4)->timeout(8)
            // A redirect could carry the secret to another server.
            ->withOptions(['allow_redirects' => false, 'verify' => ! $this->connection->allow_insecure]);

        try {
            $response = $this->signIn($request)->get("{$base}/{$path}", $query);
        } catch (ConnectionException) {
            throw new ToolException('Could not reach the server.');
        }

        if (! $response->successful()) {
            throw new ToolException(match ($response->status()) {
                401, 403 => 'The server refused the sign-in.',
                404 => 'The server does not know that device.',
                default => "The server answered with HTTP {$response->status()}.",
            });
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw new ToolException('The server sent an answer we could not read.');
        }

        return $body;
    }
}
