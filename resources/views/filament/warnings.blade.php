@php($telco = ($record = $getRecord()) instanceof \App\Models\Telco ? $record : $record?->telco)
@php($notes = $telco?->notes()->warnings()->with('attachments')->get() ?? collect())
@php($windows = $telco?->maintenanceWindows()->where('starts_at', '<=', now())->where('ends_at', '>=', now())->get() ?? collect())
<div style="display:grid;gap:.5rem">
    @foreach ($notes as $note)
        <div role="alert" style="border-left:4px solid #dc2626;background:rgb(220 38 38 / .1);padding:.5rem .75rem;border-radius:.5rem;font-size:.875rem"><div style="white-space:pre-line"><strong>{{ rtrim($note->title, '.') }}.</strong> {{ $note->body }}</div>@include('livewire.partials.files', ['files' => $note->attachments])</div>
    @endforeach
    @foreach ($windows as $window)
        <div style="border-left:4px solid #2563eb;background:rgb(37 99 235 / .1);padding:.5rem .75rem;border-radius:.5rem;font-size:.875rem"><strong>Maintenance now: {{ $window->title }}</strong> until {{ $window->ends_at->timezone(config('app.display_timezone'))->format('M j, g:i A') }}</div>
    @endforeach
</div>
