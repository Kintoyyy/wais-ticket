@php
    $files = $getRecord()->attachments()->with(['user', 'message'])->latest('id')->get();
    [$images, $others] = $files->partition(fn ($file) => $file->isImage());
    $few = 6;
@endphp
<div class="sf" x-data="{ all: false }">
    <style>
        .sf { display: grid; gap: .75rem; font-size: .8125rem; }
        .sf-images { display: grid; grid-template-columns: repeat(auto-fill, minmax(5rem, 1fr)); gap: .375rem; }
        .sf-images a { position: relative; aspect-ratio: 1; border-radius: .5rem; overflow: hidden; background: rgb(128 128 128 / .15); }
        .sf-images img { width: 100%; height: 100%; object-fit: cover; }
        .sf-images em { position: absolute; inset: auto 0 0; padding: .0625rem .25rem; background: #fef3c7; color: #713f12; font-size: .6875rem; font-style: normal; }
        .sf-files { display: grid; gap: .125rem; }
        .sf-files a { display: flex; gap: .625rem; align-items: center; min-width: 0; padding: .375rem; border-radius: .5rem; }
        .sf-files a:hover { background: rgb(128 128 128 / .12); }
        .sf-files b { flex: none; width: 2.5rem; padding: .25rem 0; border-radius: .375rem; background: rgb(13 148 136 / .15); text-align: center; font-size: .625rem; font-weight: 700; text-transform: uppercase; }
        .sf-files span { min-width: 0; } .sf-files span > * { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .sf-files small { font-size: .75rem; opacity: .7; }
        .sf-more { justify-self: start; text-decoration: underline; }
    </style>
    @if ($files->isEmpty())
        <p style="opacity:.7">Photos and files sent in the chat will show here.</p>
    @endif
    @if ($images->isNotEmpty())
        <div class="sf-images">
            @foreach ($images->values() as $i => $file)
                <a href="{{ route('attachments.show', $file) }}" target="_blank" rel="noopener" data-preview="image" data-name="{{ $file->name }}" wire:key="sf{{ $file->id }}"
                    title="{{ $file->name }} · {{ $file->user?->name }}" @if ($i >= $few) x-cloak x-show="all" @endif>
                    <img src="{{ route('attachments.show', $file) }}" alt="{{ $file->name }}" loading="lazy">
                    @if ($file->message?->is_internal)<em>Internal</em>@endif
                </a>
            @endforeach
        </div>
    @endif
    @if ($others->isNotEmpty())
        <div class="sf-files">
            @foreach ($others->values() as $i => $file)
                <a href="{{ route('attachments.show', $file) }}" target="_blank" rel="noopener" data-preview="{{ $file->previewKind() }}" data-name="{{ $file->name }}" wire:key="sf{{ $file->id }}"
                    @if ($i >= $few) x-cloak x-show="all" @endif>
                    <b>{{ Str::limit(pathinfo($file->name, PATHINFO_EXTENSION) ?: 'file', 4, '') }}</b>
                    <span>
                        <span>{{ $file->name }}</span>
                        <small>{{ collect([$file->message?->is_internal ? 'Internal' : null, $file->user?->name, $file->created_at->timezone(config('app.display_timezone'))->format('M j'), Number::fileSize($file->size)])->filter()->implode(' · ') }}</small>
                    </span>
                </a>
            @endforeach
        </div>
    @endif
    @if ($images->count() > $few || $others->count() > $few)
        <button type="button" class="sf-more" x-on:click="all = ! all" x-text="all ? 'Show fewer' : 'Show all {{ $files->count() }}'"></button>
    @endif
</div>
