<?php

namespace App\Livewire;

use App\Http\Controllers\DeviceGraphController;
use App\Models\Asset;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** A device's graphs and logs from LibreNMS. Loaded after the page, so a slow server never holds it up. */
#[Lazy]
class DeviceMonitor extends Component
{
    private const STEP = 30;

    private const MOST = 300;

    #[Locked]
    public int $assetId;

    #[Locked]
    public int $limit = self::STEP;

    public int $days = 1;

    public string $log = 'eventlog';

    public function mount(Asset $record): void
    {
        $this->assetId = $record->id;
    }

    public function placeholder(): string
    {
        return '<div style="font-size:.875rem;opacity:.7">Getting graphs and logs from LibreNMS…</div>';
    }

    public function updatedLog(): void
    {
        $this->limit = self::STEP;
    }

    public function more(): void
    {
        $this->limit = min($this->limit + self::STEP, self::MOST);
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $asset = Asset::with('connection')->findOrFail($this->assetId);
        abort_unless($asset->hasLiveMonitoring(), 404);

        $faults = $asset->alerts()->unhandled()->with('ticket')->latest('raised_at')->limit(50)->get();
        $client = new LibreNmsClient($asset->connection);
        $days = isset(DeviceGraphController::DAYS[$this->days]) ? $this->days : 1;
        $log = isset(LibreNmsClient::LOGS[$this->log]) ? $this->log : 'eventlog';

        $graphs = $this->ask("graphs:{$asset->id}", 300, fn () => $client->graphs($asset->librenms_device_id));
        // A server that didn't answer is not worth asking again straight away.
        $logs = $graphs['down'] ? $graphs : $this->ask("logs:{$asset->id}:{$log}:{$this->limit}", 60, fn () => $client->logs($asset->librenms_device_id, $log, $this->limit));

        return view('livewire.device-monitor', [
            'asset' => $asset,
            'faults' => $faults,
            'graphs' => $graphs,
            'logs' => $logs,
            'range' => $days,
            'ranges' => DeviceGraphController::DAYS,
            'kind' => $log,
            'kinds' => LibreNmsClient::LOGS,
            'hasMore' => count($logs['items']) === $this->limit && $this->limit < self::MOST,
        ]);
    }

    /** Failures are remembered for a minute too. @return array{items: array, error: ?string, down: bool} */
    private function ask(string $key, int $seconds, Closure $ask): array
    {
        return Cache::get("device-{$key}") ?? tap($this->answer($ask), fn (array $answer) => Cache::put("device-{$key}", $answer, $answer['error'] ? 60 : $seconds));
    }

    /** @return array{items: array, error: ?string, down: bool} */
    private function answer(Closure $ask): array
    {
        try {
            return ['items' => $ask(), 'error' => null, 'down' => false];
        } catch (LibreNmsException $e) {
            return ['items' => [], 'error' => $e->getMessage(), 'down' => $e->status === null];
        }
    }
}
