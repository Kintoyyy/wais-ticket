@extends('mail.layout')

@section('preview', $intro)

@section('card')
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr><td align="center" bgcolor="#0f766e" style="padding:36px 28px;background:#0f766e;color:#ffffff">
            @if ($logo)
                <img src="{{ isset($message) ? $message->embed($logo) : '' }}" height="64" alt="{{ $place }}" style="display:inline-block;height:64px;max-width:200px;background:#ffffff;padding:8px;border-radius:14px">
            @else
                <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" width="64" height="64" bgcolor="#ffffff" style="width:64px;height:64px;border-radius:16px;font-size:24px;font-weight:700;color:#0f766e">{{ $initials }}</td></tr></table>
            @endif
            <h1 style="margin:18px 0 6px;font-size:24px;line-height:1.3;color:#ffffff">{{ $heading }}</h1>
            <div style="font-size:15px;line-height:1.5;color:#d5f5ef">{{ $intro }}</div>
        </td></tr>
        <tr><td style="padding:28px">
            <div style="font-size:15px;line-height:1.6">Hi {{ $name }},<br><br>{{ $why }}</div>
            <table role="presentation" align="center" cellpadding="0" cellspacing="0" border="0"><tr><td align="center">@include('mail.button')</td></tr></table>
            <div style="margin-top:12px;text-align:center;font-size:13px;color:#6b7280">This link is only for you, and works until {{ $until }}.</div>

            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:28px;background:#f6f9f8;border:1px solid #e3ebe8;border-radius:12px">
                <tr><td style="padding:16px 18px 6px;font-size:12px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:#0f766e">{{ $detailsTitle }}</td></tr>
                @foreach ($details as $label => $value)
                    <tr><td style="padding:6px 18px {{ $loop->last ? '16px' : '6px' }};font-size:14px;line-height:1.45">
                        <div style="color:#6b7280;font-size:12px">{{ $label }}</div>
                        <div style="color:#0f172a;font-weight:600;overflow-wrap:anywhere">{{ $value }}</div>
                    </td></tr>
                @endforeach
            </table>

            <div style="margin-top:26px;font-size:15px;font-weight:700;color:#0f172a">What you can do</div>
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:6px">
                @foreach ($steps as $step)
                    <tr>
                        <td width="22" valign="top" style="padding:6px 0;font-size:15px;font-weight:700;color:#0f766e">&#10003;</td>
                        <td style="padding:6px 0;font-size:14px;line-height:1.5">{{ $step }}</td>
                    </tr>
                @endforeach
            </table>
        </td></tr>
        <tr><td style="padding:16px 28px 22px;border-top:1px solid #e8eeec;font-size:12px;line-height:1.6;color:#6b7280">
            Button not working? Copy this into your browser:<br><a href="{{ $url }}" style="color:#0f766e;word-break:break-all">{{ $url }}</a>
        </td></tr>
    </table>
@endsection

@section('end', 'Not expecting this? You can ignore it.')
