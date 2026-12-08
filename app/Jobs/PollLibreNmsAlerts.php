<?php

namespace App\Jobs;

use App\Enums\Role;
use App\Models\LibrenmsConnection;
use App\Models\User;
use App\Notifications\MonitoringDown;
use App\Services\LibreNms\AlertTicketService;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/** One job per telco, so a slow LibreNMS server never delays the others. */
class PollLibreNmsAlerts implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 120;

    private const WARN_AFTER_MINUTES = 5;

    public function __construct(public int $connectionId) {}

    public function uniqueId(): string
    {
        return (string) $this->connectionId;
    }

    public function handle(AlertTicketService $service): void
    {
        $connection = LibrenmsConnection::find($this->connectionId);

        if (! $connection?->isMonitored()) {
            return;
        }

        try {
            $client = new LibreNmsClient($connection);
            $alerts = $client->openAlerts();
            $rules = $alerts ? $client->rules() : [];
        } catch (LibreNmsException $e) {
            $this->recordFailure($connection, $e->getMessage());

            return;
        }

        $service->process($connection, $alerts, $rules);

        $connection->forceFill([
            'last_success_at' => now(), 'failing_since' => null, 'failure_notified_at' => null, 'last_error' => null,
        ])->save();
    }

    private function recordFailure(LibrenmsConnection $connection, string $error): void
    {
        $connection->forceFill(['failing_since' => $connection->failing_since ?? now(), 'last_error' => $error])->save();

        if ($connection->failure_notified_at || $connection->failing_since->gt(now()->subMinutes(self::WARN_AFTER_MINUTES))) {
            return;
        }

        $connection->forceFill(['failure_notified_at' => now()])->save();
        $people = User::whereNull('telco_id')->where('is_active', true)->whereIn('role', [Role::Admin, Role::Supervisor])->get();
        Notification::send($people, new MonitoringDown($connection->telco, $error));
    }
}
