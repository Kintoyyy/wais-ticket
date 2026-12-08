<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b">
<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;padding:24px">
    @if ($footer)<div style="color:#71717a;font-size:12px;margin-bottom:16px">{{ $footer }}</div>@endif
    <div style="font-weight:bold;color:#0f766e">{{ config('app.name') }}</div>
    <h1 style="font-size:18px;margin:12px 0">{{ $heading }}</h1>
    <div style="font-size:15px;line-height:1.55;overflow-wrap:anywhere">{!! nl2br(e($body)) !!}</div>
    @if ($url)
        <p style="margin:24px 0 0"><a href="{{ $url }}" style="display:inline-block;background:#0f766e;color:#ffffff;text-decoration:none;padding:12px 20px;border-radius:8px;font-weight:bold">{{ $button }}</a></p>
    @endif
</div>
</body>
</html>
