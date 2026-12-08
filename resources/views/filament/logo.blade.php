{{-- To use your own logo, replace public/icons/logo.svg. --}}
@php($companyLogo = auth()->user()?->telco?->logoUrl())
<div style="display:flex;align-items:center;gap:.625rem;height:100%">
    <img src="/icons/logo.svg?v=1" alt="" style="height:100%;width:auto">
    <span style="font-size:1.125rem;font-weight:700;letter-spacing:-.01em;white-space:nowrap">{{ config('app.name') }}</span>
    @if ($companyLogo)
        <span style="width:1px;height:70%;background:rgb(128 128 128 / .4)"></span>
        <img src="{{ $companyLogo }}" alt="{{ auth()->user()->telco->name }}" style="max-height:100%;max-width:7rem;object-fit:contain">
    @endif
</div>
