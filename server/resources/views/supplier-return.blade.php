<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
    @page { margin: 34px 38px 46px; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 9px; line-height: 1.4; color: #0f172a; margin: 0; }
    table { width: 100%; border-collapse: collapse; }
    td, th { vertical-align: top; text-align: left; }
    .muted { color: #526077; }
    .right { text-align: right; }
    .title { font-size: 14px; font-weight: bold; }
    .lines { margin-top: 16px; }
    .lines th { font-size: 8px; color: #526077; border-bottom: 1px solid #cbd5e1; padding: 4px 5px; }
    .lines td { border-bottom: 1px solid #e2e8f0; padding: 7px 5px; }
    .blank { border-bottom: 1px solid #94a3b8 !important; }
</style>
</head>
<body>
    @php($money = fn ($amount) => \Fleetbase\Pallet\Support\PurchaseDocument::money($amount, $return['currency']))
    <table><tr>
        <td><span class="title">RETURN NOTE</span><br><b>{{ $return['number'] }}</b><br><span class="muted">From {{ $return['order']['number'] ?? '' }}</span></td>
        <td class="right">Their authorisation <b>{{ $return['rma_number'] }}</b><br><span class="muted">{{ $return['ship_by'] }}@if ($return['pickup_at']) · pickup {{ \Illuminate\Support\Carbon::parse($return['pickup_at'])->format('M j, Y') }}@endif</span></td>
    </tr></table>
    <p><span class="muted">Return to</span><br><b>{{ $return['supplier'] }}</b><br>{{ $address }}</p>
    <table class="lines">
        <thead><tr><th>Product</th><th>SKU</th><th>Lot or serial</th><th>Reason</th><th class="right">Units</th><th class="right">Value</th></tr></thead>
        <tbody>
        @foreach ($return['lines'] as $line)
            <tr><td>{{ $line['product'] }}</td><td>{{ $line['sku'] }}</td><td>{{ $line['lot'] }}</td><td>{{ $line['reason'] }}</td><td class="right">{{ $line['quantity'] }}</td><td class="right">{{ $money($line['unit_cost'] * $line['quantity']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <p class="right">{{ $return['units'] }} units · {{ $return['settle_as'] === 'replacement' ? 'Replacement asked for' : 'Credit expected ' . $money($return['credit']) }}</p>
    <p class="muted" style="margin-top:40px">Handed over by ______________________ &nbsp;&nbsp; Received by ______________________ &nbsp;&nbsp; Date ______________</p>
</body>
</html>
