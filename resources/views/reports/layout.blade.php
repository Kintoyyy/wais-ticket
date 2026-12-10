{{-- Every PDF. The PDF maker understands tables and plain styles, not flexbox or grid. --}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 40px 44px 64px; }
        body { font-family: "DejaVu Sans", sans-serif; color: #18181b; font-size: 11px; line-height: 1.2; }
        table { width: 100%; border-collapse: collapse; }
        td, th { vertical-align: top; text-align: left; word-wrap: break-word; }
        tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        h2 { font-size: 14px; margin: 20px 0 8px; page-break-after: avoid; }
        .muted { color: #52525b; }
        .right { text-align: right; }
        .nowrap { white-space: nowrap; }
        .top { background: #0f766e; color: #fff; border-radius: 10px; margin-bottom: 18px; }
        .top td { padding: 16px 18px; vertical-align: middle; }
        .top .name { font-size: 20px; font-weight: bold; line-height: 1.2; }
        .top .brand { text-align: right; width: 36%; }
        .top img { width: 34px; height: 34px; }
        .tiles { border-collapse: separate; border-spacing: 0; table-layout: fixed; margin-bottom: 8px; }
        .tiles td { border: 1px solid #d4d4d8; border-radius: 8px; padding: 10px; font-size: 10px; }
        .tiles td.gap { border: 0; padding: 0; }
        .tiles .value { font-size: 15px; font-weight: bold; line-height: 1.3; white-space: nowrap; }
        .tiles td.strong { background: #ccfbf1; border-color: #0f766e; }
        .list th { background: #f4f4f5; font-size: 10px; padding: 6px 8px; border-bottom: 1px solid #a1a1aa; }
        .list td { padding: 5px 8px; border-bottom: 1px solid #e4e4e7; }
        .list .total td { font-weight: bold; border-bottom: 0; border-top: 1px solid #a1a1aa; }
        .box { background: #f4f4f5; border-left: 3px solid #0f766e; padding: 10px 14px; }
        .together { page-break-inside: avoid; }
        .bars td { padding: 3px 0; vertical-align: middle; }
        .bar { background: #0f766e; height: 9px; margin-top: 4px; border-radius: 0 4px 4px 0; }
        .foot { position: fixed; bottom: -38px; left: 0; right: 0; font-size: 9px; color: #52525b; border-top: 1px solid #d4d4d8; padding-top: 6px; }
        .page:after { content: "Page " counter(page); }
        .doc-head td { vertical-align: top; }
        .doc-head .from { font-size: 10px; color: #3f3f46; line-height: 1.35; }
        .doc-head .from .who { font-size: 15px; font-weight: bold; color: #0f766e; margin: 4px 0 2px; }
        .doc-head .title { font-size: 22px; font-weight: bold; letter-spacing: 1px; color: #0f766e; text-align: right; }
        .meta td { padding: 2px 0 2px 12px; font-size: 10.5px; }
        .meta td.label { color: #52525b; text-align: right; }
        .meta td.value { font-weight: bold; text-align: right; white-space: nowrap; }
        .parties { border-top: 2px solid #0f766e; margin: 14px 0 16px; }
        .parties td { padding-top: 10px; line-height: 1.35; }
        .caption { font-size: 9px; font-weight: bold; color: #0f766e; text-transform: uppercase; letter-spacing: .6px; margin-bottom: 3px; }
        .due-box { border: 1.5px solid #0f766e; background: #f0fdfa; border-radius: 8px; padding: 10px 12px; }
        .due-box .big { font-size: 20px; font-weight: bold; }
        .sum td { padding: 4px 8px; }
        .sum .grand td { font-size: 13px; font-weight: bold; background: #ccfbf1; border-top: 1.5px solid #0f766e; padding: 7px 8px; }
        .stamp { display: inline-block; padding: 2px 8px; border-radius: 10px; font-size: 9px; font-weight: bold; }
        .stamp.paid { background: #dcfce7; color: #166534; }
        .stamp.late { background: #fee2e2; color: #991b1b; }
        .stamp.part { background: #fef3c7; color: #92400e; }
        .stamp.open { background: #f4f4f5; color: #3f3f46; }
    </style>
</head>
<body>
    <div class="foot"><table><tr><td>@yield('footer')</td><td class="right page nowrap" style="width:80px"></td></tr></table></div>
    @hasSection('header')
        @yield('header')
    @else
        <div class="top">
            <table><tr>
                <td><div class="name">@yield('company')</div><div>@yield('about')</div></td>
                <td class="brand"><img src="data:image/svg+xml;base64,{{ base64_encode(file_get_contents(public_path('icons/logo.svg'))) }}" alt=""><div style="font-weight:bold">{{ config('app.name') }}</div></td>
            </tr></table>
        </div>
    @endif
    @yield('content')
</body>
</html>
