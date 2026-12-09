{!! $heading !!}

Hi {!! $name !!},

{!! $intro !!} {!! $why !!}

{!! $button !!}: {!! $url !!}

This link is only for you, and works until {!! $until !!}.

{!! $detailsTitle !!}
@foreach ($details as $label => $value)
{!! $label !!}: {!! $value !!}
@endforeach

What you can do
@foreach ($steps as $step)
- {!! $step !!}
@endforeach

Not expecting this? You can ignore it.
