@extends('mail.layout')

@if ($footer)
    @section('top')
        <tr><td style="padding:0 4px 14px;font-size:12px;color:#6b7280">{{ $footer }}</td></tr>
    @endsection
@endif

@section('card')
    <div style="padding:28px">
        <h1 style="margin:0 0 12px;font-size:20px;line-height:1.35;color:#0f172a">{{ $heading }}</h1>
        <div style="font-size:15px;line-height:1.6;overflow-wrap:anywhere">{!! nl2br(e($body)) !!}</div>
        @if ($url)
            @include('mail.button')
        @endif
    </div>
@endsection
