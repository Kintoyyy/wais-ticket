<?php

namespace App\Jobs;

use App\Models\LibrenmsConnection;
use App\Services\LibreNms\DeviceSync;
use App\Services\LibreNms\LibreNmsException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncLibreNmsDevices implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public int $uniqueFor = 600;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(DeviceSync $sync): void
    {
        $connection = LibrenmsConnection::find($this->connectionId);

        if (! $connection?->isMonitored()) {
            return;
        }

        try {
            $sync->run($connection);
        } catch (LibreNmsException $e) {
            // Shown on the telco's profile. The minute-by-minute alert check raises the alarm.
            $connection->forceFill(['last_error' => $e->getMessage()])->save();
        }
    }
}
