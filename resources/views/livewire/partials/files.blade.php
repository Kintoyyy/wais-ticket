@if ($files->isNotEmpty())
    <div class="wt-files">
        @foreach ($files as $file)
            <a href="{{ route('attachments.show', $file) }}" target="_blank" rel="noopener" data-preview="{{ $file->previewKind() }}" data-name="{{ $file->name }}" @class(['wt-file' => ! $file->isImage()])>
                @if ($file->isImage())
                    <img src="{{ route('attachments.show', $file) }}" alt="{{ $file->name }}" loading="lazy">
                @else
                    {{ $file->name }}
                @endif
            </a>
        @endforeach
    </div>
@endif
