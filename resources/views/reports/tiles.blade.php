{{-- $tiles: list of [label, value, small print or null, stands out?] --}}
@php($width = (100 - 1.5 * (count($tiles) - 1)) / count($tiles))
<table class="tiles"><tr>
    @foreach ($tiles as [$label, $value, $more, $strong])
        @unless ($loop->first)<td class="gap" style="width:1.5%"></td>@endunless
        <td @class(['strong' => $strong]) style="width:{{ $width }}%"><div class="muted">{{ $label }}</div><div class="value">{{ $value }}</div>@if ($more)<div class="muted">{{ $more }}</div>@endif</td>
    @endforeach
</tr></table>
