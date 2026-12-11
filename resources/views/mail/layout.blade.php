{{-- Tables and inline styles, because many email apps ignore anything newer. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:0;background:#eef2f1;font-family:-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2937">
@hasSection('preview')<div style="display:none;max-height:0;overflow:hidden;opacity:0;mso-hide:all">@yield('preview'){{ str_repeat("\u{200C}\u{00A0}", 40) }}</div>@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#eef2f1">
    <tr><td align="center" style="padding:28px 12px">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:580px">
            @yield('top')
            <tr><td style="padding:0 4px 16px">
                <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
                    <td><img src="{{ isset($message) ? $message->embed(public_path('icons/icon-180.png')) : asset('icons/icon-180.png') }}" width="36" height="36" alt="" style="display:block;border-radius:9px"></td>
                    <td style="padding-left:10px;font-size:17px;font-weight:700;color:#0f172a">{{ config('app.name') }}</td>
                </tr></table>
            </td></tr>
            <tr><td style="background:#ffffff;border:1px solid #dfe6e4;border-radius:16px;overflow:hidden">@yield('card')</td></tr>
            <tr><td align="center" style="padding:20px 16px 0;font-size:12px;line-height:1.6;color:#6b7280">@yield('end', 'Sent by '.config('app.name'))</td></tr>
        </table>
    </td></tr>
</table>
</body>
</html>
