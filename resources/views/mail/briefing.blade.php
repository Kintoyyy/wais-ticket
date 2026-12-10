@extends('mail.layout')

@section('preview', $briefing['headline'] ?? 'What is waiting for you today')

@section('card')
    <div style="padding:28px;font-size:14px;color:#0f172a">
        <div style="font-size:12px;color:#6b7280">{{ $briefing['facts']['today'] }}</div>
        <h1 style="margin:2px 0 14px;font-size:20px;line-height:1.35">Good morning, {{ $name }}</h1>
        @include('briefing.body', ['briefing' => $briefing])
        @include('mail.button', ['url' => $url, 'button' => 'Open in '.config('app.name')])
    </div>
@endsection

@section('end')
    You get this each working morning because you turned it on. Turn it off on the Morning briefing page in {{ config('app.name') }}.
@endsection
