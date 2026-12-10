@php($upstreams = collect($getRecord()?->upstreams)->filter(fn ($upstream) => filled($upstream['name'] ?? null)))
@php($phone = fn (?string $number) => $number ? '<a href="tel:'.e(preg_replace('/[^\d+]/', '', $number)).'" style="text-decoration:underline">'.e($number).'</a>' : null)
@php($email = fn (?string $address) => $address ? '<a href="mailto:'.e($address).'" style="text-decoration:underline">'.e($address).'</a>' : null)
<div style="display:grid;gap:.75rem;font-size:.875rem">
    <div style="font-weight:500">Upstream providers</div>
    @forelse ($upstreams as $upstream)
        <div style="display:grid;gap:.125rem">
            <div><strong>{{ $upstream['name'] }}</strong>@if (filled($upstream['circuit'] ?? null)) <span style="opacity:.7">{{ $upstream['circuit'] }}</span>@endif</div>
            @if (filled($upstream['hotline'] ?? null) || filled($upstream['noc_email'] ?? null))
                <div>NOC: {!! collect([$phone($upstream['hotline'] ?? null), $email($upstream['noc_email'] ?? null)])->filter()->implode(' · ') !!}</div>
            @endif
            @if (filled($upstream['account_manager'] ?? null) || filled($upstream['account_manager_phone'] ?? null) || filled($upstream['account_manager_email'] ?? null))
                <div>Account manager: {!! collect([e($upstream['account_manager'] ?? ''), $phone($upstream['account_manager_phone'] ?? null), $email($upstream['account_manager_email'] ?? null)])->filter()->implode(' · ') !!}</div>
            @endif
            @if (filled($upstream['notes'] ?? null))
                <div style="opacity:.7;white-space:pre-line">{{ $upstream['notes'] }}</div>
            @endif
        </div>
    @empty
        <span style="opacity:.6">Not set</span>
    @endforelse
</div>
