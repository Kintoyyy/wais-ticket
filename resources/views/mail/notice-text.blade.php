@if ($footer)
{{ $footer }}

@endif
{!! $heading !!}

{!! $body !!}
@if ($url)

{{ $button }}: {!! $url !!}
@endif
