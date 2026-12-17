<!doctype html>
<html>
<head>
<meta charset="utf-8">
<title>{{ count($papers) === 1 ? $papers[0]['number'] : 'Purchase orders' }}</title>
<style>
    @page { margin: 34px 38px 46px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 8.5px; line-height: 1.4; color: #0f172a; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; text-align: left; padding: 0; }
    .sheet { page-break-after: always; }
    .sheet:last-child { page-break-after: auto; }
    .company { font-size: 13px; font-weight: bold; }
    .muted { color: #526077; }
    .right { text-align: right; }
    .title { font-size: 14px; font-weight: bold; }
    .band { margin-top: 10px; padding: 6px 8px; border: 1px solid #cbd5e1; background: #f1f5f9; }
    .meta { margin-top: 14px; }
    .meta td { width: 25%; padding-right: 10px; }
    .lines { margin-top: 14px; }
    .lines th { font-size: 7.5px; color: #526077; border-bottom: 1px solid #cbd5e1; padding: 4px 5px; }
    .lines td { border-bottom: 1px solid #e2e8f0; padding: 5px; }
    .lines tr { page-break-inside: avoid; }
    .end { margin-top: 12px; }
    .sums td { padding: 2px 0; }
    .sums .all td { border-top: 1px solid #cbd5e1; padding-top: 4px; font-size: 10px; font-weight: bold; }
    .foot { margin-top: 18px; color: #526077; font-size: 7.5px; }
</style>
</head>
<body>
@foreach ($papers as $paper)
<div class="sheet">
    <table>
        <tr>
            <td>
                @if ($paper['logo'])<img src="{{ $paper['logo'] }}" style="max-height:34px;max-width:160px;margin-bottom:6px"><br>@endif
                <span class="company">{{ $paper['company'] }}</span><br>
                <span class="muted">{{ $paper['address'] }}@if ($paper['tax_number'])<br>{{ $paper['tax_number'] }}@endif</span>
            </td>
            <td class="right"><span class="title">PURCHASE ORDER</span><br><b>{{ $paper['number'] }}</b><br><span class="muted">Revision {{ $paper['revision'] }} · {{ $paper['printed_on'] }}</span></td>
        </tr>
    </table>
    @if ($paper['supersedes'])
        <div class="band"><b>Revision {{ $paper['revision'] }} · supersedes revision {{ $paper['supersedes']['revision'] }} of {{ $paper['supersedes']['date'] }}</b>
            @foreach ($paper['supersedes']['changes'] as $change)<br>{{ $change }}@endforeach
            @if ($paper['supersedes']['note'])<br>{{ $paper['supersedes']['note'] }}@endif
        </div>
    @endif
    <table class="meta">
        <tr>
            <td><span class="muted">Supplier</span><br><b>{{ $paper['supplier']['name'] }}</b>@foreach ($paper['supplier']['lines'] as $line)<br>{{ $line }}@endforeach</td>
            <td><span class="muted">Ship to</span><br><b>{{ $paper['ship_to']['name'] }}</b>@foreach ($paper['ship_to']['lines'] as $line)<br>{{ $line }}@endforeach</td>
            <td><span class="muted">Terms</span>@foreach ($paper['terms'] as $line)<br>{{ $line }}@endforeach</td>
            <td>
                <table>
                    @foreach ($paper['facts'] as $fact)<tr><td class="muted">{{ $fact['label'] }}</td><td class="right">{{ $fact['value'] }}</td></tr>@endforeach
                </table>
            </td>
        </tr>
    </table>
    <table class="lines">
        <thead><tr><th>#</th><th>Your SKU</th><th>Our SKU</th><th>Description</th><th class="right">Qty</th><th>UoM</th><th class="right">Unit</th><th class="right">Disc</th><th class="right">Amount</th></tr></thead>
        <tbody>
            @foreach ($paper['lines'] as $line)
                <tr><td>{{ $line['at'] }}</td><td>{{ $line['supplier_sku'] }}</td><td>{{ $line['sku'] }}</td><td>{{ $line['name'] }}</td><td class="right">{{ $line['quantity'] }}</td><td>{{ $line['unit'] }}</td><td class="right">{{ $line['unit_cost'] }}</td><td class="right">{{ $line['discount'] }}</td><td class="right">{{ $line['amount'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
    <table class="end">
        <tr>
            <td style="width:58%;padding-right:20px"><span class="muted">Notes</span><br>{!! nl2br(e($paper['notes'])) !!}</td>
            <td>
                <table class="sums">
                    @foreach ($paper['sums'] as $sum)<tr @class(['all' => $sum['is_total']])><td>{{ $sum['label'] }}</td><td class="right">{{ $sum['value'] }}</td></tr>@endforeach
                </table>
            </td>
        </tr>
    </table>
    <div class="foot">{{ $paper['approved'] }}@if ($paper['footer'])<br>{{ $paper['footer'] }}@endif</div>
</div>
@endforeach
</body>
</html>
