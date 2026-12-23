<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $paper['number'] }}</title>
<style>
    @page { margin: 34px 38px 46px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; line-height: 1.4; color: #0f172a; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; text-align: left; padding: 0; }
    .company { font-size: 13px; font-weight: bold; }
    .muted { color: #526077; }
    .right { text-align: right; }
    .title { font-size: 14px; font-weight: bold; }
    .meta { margin-top: 16px; }
    .meta td { padding-right: 10px; }
    .lines { margin-top: 16px; }
    .lines th { font-size: 7.5px; color: #526077; border-bottom: 1px solid #cbd5e1; padding: 4px 5px; }
    .lines td { border-bottom: 1px solid #e2e8f0; padding: 5px; }
    .sums { width: 42%; margin: 12px 0 0 58%; }
    .sums td { padding: 2px 5px; }
    .sums tr:last-child td { border-top: 1px solid #cbd5e1; padding-top: 4px; font-size: 10px; font-weight: bold; }
    .foot { margin-top: 18px; color: #526077; font-size: 7.5px; }
</style>
</head>
<body>
    <table>
        <tr>
            <td><span class="company">{{ $paper['company'] }}</span><br><span class="muted">{{ $paper['address'] }}@if ($paper['tax_number'])<br>{{ $paper['tax_number'] }}@endif</span></td>
            <td class="right"><span class="title">{{ $paper['title'] }}</span><br><b>{{ $paper['number'] }}</b><br><span class="muted">{{ $paper['date'] }}</span></td>
        </tr>
    </table>
    <table class="meta">
        <tr>
            <td style="width:40%"><span class="muted">Customer</span><br><b>{{ $paper['customer']['name'] }}</b>@if ($paper['customer']['line'])<br>{{ $paper['customer']['line'] }}@endif</td>
            @foreach ($paper['facts'] as [$label, $value])<td><span class="muted">{{ $label }}</span><br>{{ $value }}</td>@endforeach
        </tr>
    </table>
    <table class="lines">
        <thead><tr>@foreach ($paper['heads'] as $at => $head)<th @class(['right' => $at > 1 && $head !== 'Reason'])>{{ $head }}</th>@endforeach</tr></thead>
        <tbody>
            @foreach ($paper['lines'] as $line)<tr>@foreach ($line as $at => $cell)<td @class(['right' => $at > 1 && $paper['heads'][$at] !== 'Reason'])>{{ $cell }}</td>@endforeach</tr>@endforeach
        </tbody>
    </table>
    @if ($paper['sums'])<table class="sums">@foreach ($paper['sums'] as [$label, $value])<tr><td>{{ $label }}</td><td class="right">{{ $value }}</td></tr>@endforeach</table>@endif
    @if ($paper['foot'])<div class="foot">{{ $paper['foot'] }}</div>@endif
</body>
</html>
