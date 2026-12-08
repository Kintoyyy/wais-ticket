<?php

namespace App\Livewire;

use App\Models\Asset;
use App\Models\Ticket;
use App\Models\ToolConnection;
use App\Services\Tools\OxidizedClient;
use App\Services\Tools\ToolException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** What changed on a router before it broke. */
#[Lazy]
class ConfigHistory extends Component
{
    #[Locked]
    public ?int $assetId = null;

    #[Locked]
    public string $openedAt = '';

    public ?string $shown = null;

    public function mount(Ticket $record): void
    {
        $this->assetId = $record->asset_id;
        $this->openedAt = $record->created_at->toIso8601String();
    }

    public function placeholder(): string
    {
        return '<div style="font-size:.875rem;opacity:.7">Looking for config changes…</div>';
    }

    public function show(string $oid): void
    {
        $this->shown = $this->shown === $oid ? null : $oid;
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->isStaff(), 403);
        $asset = Asset::find($this->assetId);
        $connection = $asset ? ToolConnection::where(['telco_id' => $asset->telco_id, 'kind' => ToolConnection::OXIDIZED, 'is_enabled' => true])->first() : null;
        $versions = $lines = [];
        $error = null;

        if ($connection) {
            $client = new OxidizedClient($connection);

            try {
                $versions = Cache::remember("config-versions:{$asset->id}", 120, fn () => array_map(
                    fn (array $v) => ['oid' => $v['oid'], 'at' => $v['at']?->timestamp], $client->versions($asset)));
                $lines = $this->shown ? $client->changes($asset, $this->shown) : [];
            } catch (ToolException $e) {
                $error = $e->getMessage();
            }
        }

        return view('livewire.config-history', compact('connection', 'versions', 'lines', 'error') + ['timezone' => config('app.display_timezone'), 'opened' => strtotime($this->openedAt)]);
    }
}
