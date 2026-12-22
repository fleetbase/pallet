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
    <table><tr>
        <td><span class="title">RECEIVING LIST</span><br><b>{{ $order->order_number }}</b> · {{ $number }}<br><span class="muted">{{ $order->supplier?->name }} · {{ $order->warehouse?->name }}@if ($order->expected_delivery_at) · due {{ $order->expected_delivery_at->format('M j, Y') }}@endif</span></td>
        <td class="right muted">Delivery note ________________<br><br>Arrived ________________<br><br>Counted by ________________</td>
    </tr></table>
    <p class="muted">Count what is there. The quantities ordered are left out on purpose.</p>
    <table class="lines">
        <thead><tr><th>Product</th><th>SKU</th><th>Supplier SKU</th><th>Asks for</th><th style="width:60px">Good</th><th style="width:60px">Damaged</th><th style="width:130px">Lot, expiry or serials</th></tr></thead>
        <tbody>
        @foreach ($lines as $line)
            <tr><td>{{ $line->product?->name }}@if ($line->variant) · {{ $line->variant->name }}@endif</td><td>{{ $line->variant?->sku ?? $line->product?->sku }}</td><td>{{ $line->supplier_sku }}</td><td>{{ collect([$line->product?->is_lot_tracked ? 'Lot' : null, $line->product?->is_perishable ? 'Expiry' : null, $line->product?->is_serialized ? 'Serials' : null, $line->product?->requires_quality_check ? 'QC' : null])->filter()->implode(' · ') }}</td><td class="blank"></td><td class="blank"></td><td class="blank"></td></tr>
        @endforeach
        </tbody>
    </table>
</body>
</html>
