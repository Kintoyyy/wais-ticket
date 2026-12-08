<?php

namespace App\Livewire;

use App\Models\Asset;
use App\Models\Ticket;
use App\Models\ToolConnection;
use App\Services\LibreNms\LibreNmsClient;
use App\Services\LibreNms\LibreNmsException;
use App\Services\Tools\ProxmoxClient;
use App\Services\Tools\ToolException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** CPU, memory, disk and newest backup. Loaded after the page, so slow servers never hold up a ticket. */
#[Lazy]
class DeviceHealth extends Component
{
    #[Locked]
    public ?int $assetId = null;

    public function mount(Ticket $record): void
    {
        $this->assetId = $record->asset_id;
    }

    public function placeholder(): string
    {
        return '<div style="font-size:.875rem;opacity:.7">Checking CPU, memory and disk…</div>';
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $asset = Asset::with('connection')->find($this->assetId);

        return view('livewire.device-health', [
            'vm' => $asset ? Cache::remember("vm-status:{$asset->id}", 60, fn () => $this->vm($asset)) : [],
            'usage' => $asset ? Cache::remember("device-usage:{$asset->id}", 60, fn () => $this->usage($asset)) : [],
        ]);
    }

    /** Empty when it isn't a known VM. Backup times are stored as numbers so they survive the cache. */
    private function vm(Asset $asset): array
    {
        $connection = ToolConnection::where(['telco_id' => $asset->telco_id, 'kind' => ToolConnection::PROXMOX, 'is_enabled' => true])->first();

        if (! $connection) {
            return [];
        }

        try {
            $status = (new ProxmoxClient($connection))->status($asset);
        } catch (ToolException $e) {
            return ['error' => 'Proxmox: '.$e->getMessage()];
        }

        return $status ? [...$status, 'backup' => $status['backup']?->timestamp] : [];
    }

    /** @return list<array{name: string, percent: float}> */
    private function usage(Asset $asset): array
    {
        if (! $asset->connection?->is_enabled || ! $asset->librenms_device_id) {
            return [];
        }

        try {
            return (new LibreNmsClient($asset->connection))->usage($asset->librenms_device_id);
        } catch (LibreNmsException) {
            return [];
        }
    }
}
