<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>Manifest</title>
<style>
    @page { margin: 34px 38px 46px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; line-height: 1.4; color: #0f172a; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; text-align: left; padding: 0; }
    .company { font-size: 13px; font-weight: bold; }
    .muted { color: #526077; }
    .right { text-align: right; }
    .title { font-size: 14px; font-weight: bold; }
    h2 { margin: 16px 0 4px; font-size: 10px; }
    .lines th { font-size: 7.5px; color: #526077; border-bottom: 1px solid #cbd5e1; padding: 4px 5px; }
    .lines td { border-bottom: 1px solid #e2e8f0; padding: 5px; }
    .lines tr { page-break-inside: avoid; }
    .box { display: inline-block; width: 9px; height: 9px; border: 1px solid #526077; }
    .sign { margin-top: 34px; }
    .sign td { width: 33%; padding-right: 18px; }
    .sign span { display: block; border-top: 1px solid #94a3b8; padding-top: 3px; }
</style>
</head>
<body>
<table>
    <tr>
        <td><span class="company">{{ $manifest['company'] }}</span>@if ($manifest['title'])<br><span class="muted">{{ $manifest['title'] }}</span>@endif</td>
        <td class="right"><span class="title">MANIFEST</span><br><span class="muted">{{ $manifest['printed_on'] }}</span><br>{{ $manifest['orders'] }} {{ $manifest['orders'] === 1 ? 'order' : 'orders' }} · {{ $manifest['cartons'] }} {{ $manifest['cartons'] === 1 ? 'carton' : 'cartons' }}@if ($manifest['weight']) · {{ $manifest['weight'] }} kg @endif</td>
    </tr>
</table>
@foreach ($manifest['houses'] as $house => $lines)
    @if (count($manifest['houses']) > 1)<h2>{{ $house }}</h2>@else<h2></h2>@endif
    <table class="lines">
        <thead><tr><th></th><th>Order</th><th>Customer</th><th>Ship to</th><th>Delivery</th><th>Ship by</th><th class="right">Cartons</th><th class="right">Weight</th></tr></thead>
        <tbody>
            @foreach ($lines as $line)
                <tr><td><span class="box"></span></td><td><b>{{ $line['number'] }}</b></td><td>{{ $line['customer'] }}</td><td>{{ $line['to'] }}</td><td>{{ $line['delivery'] }}</td><td>{{ $line['ship_by'] }}</td><td class="right">{{ $line['cartons'] }}</td><td class="right">{{ $line['weight'] ? $line['weight'] . ' kg' : '—' }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endforeach
<table class="sign"><tr><td><span class="muted">Handed over by</span></td><td><span class="muted">Collected by</span></td><td><span class="muted">Date and time</span></td></tr></table>
</body>
</html>
