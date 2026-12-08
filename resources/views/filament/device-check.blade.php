<x-filament-widgets::widget>
    <x-filament::section heading="Devices that need attention" :description="$checkedAt ? 'Checked by AI '.$checkedAt->diffForHumans().'. Check before acting.' : 'Not checked yet.'">
        @if (auth()->user()->isSupervisor())
            <x-slot name="afterHeader">
                <x-filament::button size="sm" color="gray" icon="heroicon-m-sparkles" wire:click="checkAll" :disabled="$isPending">{{ $isPending ? 'Checking…' : 'Check all now' }}</x-filament::button>
            </x-slot>
        @endif
        <div @if ($isPending) wire:poll.5s @endif style="display:grid;gap:.75rem;font-size:.875rem;overflow-wrap:anywhere">
            @forelse ($found as $device)
                @if ($asset = $assets[$device['id']] ?? null)
                    <div>
                        <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap">
                            <x-filament::badge size="sm" :color="$device['status'] === 'problem' ? 'danger' : 'warning'">{{ $device['status'] === 'problem' ? 'Problem' : 'Watch' }}</x-filament::badge>
                            <a href="{{ \App\Filament\Admin\Resources\AssetResource::getUrl('view', ['record' => $asset]) }}" style="font-weight:600;text-decoration:underline">{{ $asset->name }}</a>
                            <span style="opacity:.7">{{ $device['telco']->name }}</span>
                        </div>
                        {{ $device['reason'] }} <strong>{{ $device['next_step'] }}</strong>
                    </div>
                @endif
            @empty
                <span style="opacity:.7">{{ $checkedAt ? 'Nothing found.' : 'Press "Check all now", or wait for the 7 AM check.' }}</span>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
