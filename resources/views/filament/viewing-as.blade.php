{{-- Shown on every page while an admin views the app as someone else. --}}
@php($person = auth()->user())
<div style="position:sticky;top:0;z-index:50;display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:.5rem 1rem;padding:.5rem 1rem;background:#b45309;color:#fff;font-size:.875rem">
    <span>Viewing as <strong>{{ $person->name }}</strong> ({{ $person->role->getLabel() }}{{ $person->telco ? ', '.$person->telco->name : '' }}). What you do here is done as them, and logged under your name.</span>
    <form method="POST" action="{{ route('view-as.stop') }}" style="margin:0">
        @csrf
        <button type="submit" style="background:#fff;color:#b45309;font-weight:600;border-radius:.375rem;padding:.25rem .75rem">Back to my account</button>
    </form>
</div>
