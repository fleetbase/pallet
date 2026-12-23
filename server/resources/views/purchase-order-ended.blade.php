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
        <td><span class="title">PURCHASE ORDER {{ $mark }}</span><br><b>{{ $order->order_number }}</b><br><span class="muted">{{ $order->supplier?->name }} · {{ $order->warehouse?->name }}</span></td>
        <td class="right muted">{{ now()->format('M j, Y') }}@if ($reason)<br>{{ $reason }}@endif</td>
    </tr></table>
    <table class="lines">
        <thead><tr><th>Product</th><th>Your SKU</th><th class="right">Ordered</th><th class="right">Received</th><th class="right">No longer needed</th></tr></thead>
        <tbody>
        @foreach ($order->items as $line)
            <tr><td>{{ $line->product?->name ?? $line->sku }}</td><td>{{ $line->supplier_sku }}</td><td class="right">{{ $line->quantity }}</td><td class="right">{{ (int) $line->quantity_received }}</td><td class="right">{{ $mark === 'CANCELLED' ? $line->quantity : (int) $line->closed_short }}</td></tr>
        @endforeach
        </tbody>
    </table>
</body>
</html>
