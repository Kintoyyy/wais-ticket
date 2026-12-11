@extends('mail.layout')

@php
    $badgeColors = match ($tone ?? 'neutral') {
        'danger' => 'background:#fef2f2;color:#b91c1c;border:1px solid #fecaca',
        'warning' => 'background:#fffbeb;color:#b45309;border:1px solid #fde68a',
        'info' => 'background:#f0fdfa;color:#0f766e;border:1px solid #99f6e4',
        default => 'background:#f1f5f9;color:#334155;border:1px solid #e2e8f0',
    };
@endphp

@if (! empty($preview))
    @section('preview', $preview)
@endif

@if (! empty($footer))
    @section('top')
        <tr><td style="padding:0 4px 14px;font-size:12px;color:#6b7280">{{ $footer }}</td></tr>
    @endsection
@endif

@section('card')
    <div style="padding:28px">
        @if (! empty($badge))
            <div style="margin:0 0 10px"><span style="display:inline-block;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:600;line-height:1.2;{{ $badgeColors }}">{{ $badge }}</span></div>
        @endif
        <h1 style="margin:0 0 10px;font-size:20px;line-height:1.35;color:#0f172a">{{ $heading }}</h1>
        @if (! empty($body))
            <div style="font-size:15px;line-height:1.6;color:#334155;overflow-wrap:anywhere">{!! nl2br(e($body)) !!}</div>
        @endif
        @if (! empty($meta))
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px">
                @foreach ($meta as $label => $value)
                    @if (filled($value))
                        <tr>
                            <td style="padding:8px 14px;font-size:13px;color:#64748b;width:112px;vertical-align:top;{{ $loop->last ? '' : 'border-bottom:1px solid #e2e8f0' }}">{{ $label }}</td>
                            <td style="padding:8px 14px;font-size:13px;font-weight:600;color:#0f172a;vertical-align:top;overflow-wrap:anywhere;{{ $loop->last ? '' : 'border-bottom:1px solid #e2e8f0' }}">{{ $value }}</td>
                        </tr>
                    @endif
                @endforeach
            </table>
        @endif
        @if (! empty($details))
            <div style="margin-top:16px;padding:14px 16px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px">
                <div style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;color:#64748b;margin-bottom:6px">Details</div>
                <div style="font-size:14px;line-height:1.55;color:#1e293b;overflow-wrap:anywhere">{!! nl2br(e($details)) !!}</div>
            </div>
        @endif
        @if (! empty($latest))
            <div style="margin-top:14px;padding:14px 16px;background:#ffffff;border:1px solid #e2e8f0;border-left:3px solid #0f766e;border-radius:8px">
                <div style="font-size:11px;font-weight:700;letter-spacing:0.04em;text-transform:uppercase;color:#0f766e;margin-bottom:4px">Latest update · {{ $latest['author'] }}@if (! empty($latest['time'])) · {{ $latest['time'] }}@endif</div>
                <div style="font-size:14px;line-height:1.55;color:#1e293b;overflow-wrap:anywhere">{!! nl2br(e($latest['body'])) !!}</div>
            </div>
        @endif
        @if (! empty($url))
            @include('mail.button')
        @endif
    </div>
@endsection

@if (! empty($end))
    @section('end', $end)
@endif
