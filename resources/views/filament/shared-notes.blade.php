<x-filament-panels::page>
    @forelse ($notes as $note)
        <x-filament::section :heading="$note->title"><div style="white-space:pre-line;overflow-wrap:anywhere">{{ $note->body }}</div>@include('livewire.partials.files', ['files' => $note->attachments])</x-filament::section>
    @empty
        <p style="opacity:.7">Nothing has been shared with your company yet.</p>
    @endforelse
</x-filament-panels::page>
