@php($telco = $getRecord())
@php($places = $telco->sites()->whereNotNull('lat')->whereNotNull('lng')
    ->with(['assets' => fn ($query) => $query->whereNull('archived_at')->orderBy('name')])->orderBy('name')->get()
    ->map(fn ($site) => [
        'name' => $site->name,
        'lat' => (float) $site->lat,
        'lng' => (float) $site->lng,
        'total' => $site->assets->count(),
        'up' => $site->assets->where('is_up', true)->count(),
        'down' => $site->assets->where('is_up', false)->count(),
        'devices' => $site->assets->take(50)->map(fn ($asset) => [
            'name' => $asset->name,
            'up' => $asset->is_up,
            'url' => \App\Filament\Admin\Resources\AssetResource::getUrl('view', ['record' => $asset]),
        ])->values(),
    ])->values())
<div wire:ignore
    x-data
    x-init="import(@js('/js/server-map.js?v='.filemtime(public_path('js/server-map.js')))).then(({ show }) => show($refs.map, @js($places)))">
    <div x-ref="map" style="height:22rem;border-radius:.5rem;overflow:hidden;z-index:0;position:relative"></div>
    <div style="display:flex;gap:1rem;flex-wrap:wrap;margin-top:.5rem;font-size:.75rem;opacity:.8">
        <span><span style="display:inline-block;width:.6rem;height:.6rem;border-radius:50%;background:#16a34a"></span> All up</span>
        <span><span style="display:inline-block;width:.6rem;height:.6rem;border-radius:50%;background:#dc2626"></span> Something is down</span>
        <span><span style="display:inline-block;width:.6rem;height:.6rem;border-radius:50%;background:#6b7280"></span> Not known</span>
    </div>
</div>
