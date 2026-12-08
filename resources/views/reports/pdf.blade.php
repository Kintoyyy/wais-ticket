<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $report->telco->name }} {{ $report->month->format('F Y') }}</title>
<style>body { font-family: "DejaVu Sans", sans-serif; color: #18181b; font-size: 13px; } @page { margin: 48px 52px; } tr { page-break-inside: avoid; } h2 { color: #0f766e; page-break-after: avoid; }</style></head>
<body>
    <div style="color:#0f766e;font-weight:bold">{{ config('app.name') }}</div>
    <div style="font-size:22px;font-weight:bold;margin-top:4px">{{ $report->telco->name }}</div>
    <div style="color:#52525b">Support report for {{ $report->month->format('F Y') }}</div>
    @include('reports.body')
</body>
</html>
