@if (! empty($footer))
{{ $footer }}

@endif
@if (! empty($badge))
[{{ $badge }}]
@endif
{!! $heading !!}
@if (! empty($body))

{!! $body !!}
@endif
@if (! empty($meta))

@foreach ($meta as $label => $value)
@if (filled($value))
{{ $label }}: {!! $value !!}
@endif
@endforeach
@endif
@if (! empty($details))

Details:
{!! $details !!}
@endif
@if (! empty($latest))

Latest update ({{ $latest['author'] }}@if (! empty($latest['time'])), {{ $latest['time'] }}@endif):
{!! $latest['body'] !!}
@endif
@if (! empty($url))

{{ $button }}: {!! $url !!}
@endif
@if (! empty($end))

{{ $end }}
@endif
