<?php

namespace App\Livewire;

use App\Models\Asset;
use App\Models\Ticket;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Loaded after the page, so a slow LibreNMS server never holds up a ticket. */
#[Lazy]
class DevicePanel extends Component
{
    #[Locked]
    public ?int $assetId = null;

    public function mount(Ticket $record): void
    {
        $this->assetId = $record->asset_id;
    }

    public function placeholder(): string
    {
        return '<div style="font-size:.875rem;opacity:.7">Checking the device…</div>';
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $asset = Asset::with(['connection', 'site'])->find($this->assetId);

        return view('livewire.device-panel', ['asset' => $asset, 'live' => $asset ? $this->live($asset) : null, 'timezone' => config('app.display_timezone')]);
    }

    /** @return ?array{outages: array, availability: array} null when LibreNMS could not be reached */
    private function live(Asset $asset): ?array
    {
        if (! $asset->connection?->is_enabled || ! $asset->librenms_device_id) {
            return null;
        }

        // Failures are remembered too, so an unreachable server isn't retried on every page view.
        return Cache::remember("device-panel:{$asset->id}", 60, function () use ($asset): array {
            try {
                $client = new LibreNmsClient($asset->connection);

                return ['outages' => collect($client->outages($asset->librenms_device_id))->sortByDesc('going_down')->take(3)->values()->all(),
                    'availability' => $client->availability($asset->librenms_device_id)];
            } catch (LibreNmsException) {
                return [];
            }
        }) ?: null;
    }
}
