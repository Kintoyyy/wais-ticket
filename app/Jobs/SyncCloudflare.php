<?php

namespace App\Jobs;

use App\Services\Cloudflare\CloudflareClient;
use App\Services\Cloudflare\CloudflareSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Copies our domains, subdomains and tunnels from Cloudflare. */
class SyncCloudflare implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function handle(CloudflareSync $sync): void
    {
        if (CloudflareClient::enabled()) {
            $sync->run();
        }
    }
}
