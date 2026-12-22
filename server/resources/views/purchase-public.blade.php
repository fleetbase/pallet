<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $kind === 'gone' ? 'Purchase order' : $paper['number'] }}</title>
<style>
    :root { color-scheme: light dark; --bg: #f4f6fa; --card: #fff; --text: #0f172a; --muted: #526077; --line: #d9e0ea; --accent: #2563eb; --ok: #15803d; --bad: #b42318; }
    @media (prefers-color-scheme: dark) { :root { --bg: #0f141b; --card: #171e27; --text: #e7ecf3; --muted: #9aa7b8; --line: #2b3542; --accent: #5b8cff; --ok: #4ade80; --bad: #f98b80; } }
    * { box-sizing: border-box; }
    body { margin: 0; padding: 28px 16px; background: var(--bg); color: var(--text); font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Helvetica, Arial, sans-serif; }
    main { max-width: 760px; margin: 0 auto; padding: 24px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
    h1 { margin: 0; font-size: 20px; } p { margin: 6px 0 0; } .muted { color: var(--muted); }
    .facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin: 18px 0; } .facts span { display: block; color: var(--muted); font-size: 12px; }
    .wide { overflow-x: auto; } table { width: 100%; border-collapse: collapse; } th, td { padding: 8px 10px; border-bottom: 1px solid var(--line); text-align: left; white-space: nowrap; } th { color: var(--muted); font-size: 12px; } .r { text-align: right; }
    label { display: block; margin-top: 14px; font-weight: 600; font-size: 13px; } input, textarea, select { width: 100%; margin-top: 4px; padding: 9px 10px; border: 1px solid var(--line); border-radius: 8px; background: transparent; color: inherit; font: inherit; } td input { width: 92px; margin: 0; padding: 6px 8px; } td input[type=date] { width: 150px; }
    .row { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 20px; } button { padding: 10px 18px; border: 1px solid var(--line); border-radius: 9px; background: transparent; color: inherit; font: inherit; font-weight: 600; cursor: pointer; } button.main { border-color: transparent; background: var(--accent); color: #fff; }
    .note { margin-top: 18px; padding: 12px 14px; border: 1px solid currentColor; border-radius: 10px; } .ok { color: var(--ok); } .bad { color: var(--bad); }
</style>
</head>
<body>
<main>
@if ($kind === 'gone')
    <h1>This link does not work</h1>
    <p class="muted">It may be old, or the order may have been withdrawn. Reply to the email it came in to get a new one.</p>
@elseif ($kind === 'changing')
    <h1>Purchase order {{ $paper['number'] }}</h1>
    <p class="muted">This order is being changed. You will get the new version by email; until then the one you have stands.</p>
@else
    <h1>{{ $kind === 'confirm' ? "Purchase order {$paper['number']}" : "Approve {$paper['number']}?" }}</h1>
    <p class="muted">{{ $paper['company'] }}@if ($paper['revision'] > 1) · Revision {{ $paper['revision'] }}@endif @if ($asker) · asked by {{ $asker }}@endif</p>
    <div class="facts">
        <div><span>Supplier</span>{{ $paper['supplier']['name'] }}</div>
        <div><span>Ship to</span>{{ $paper['ship_to']['name'] }}</div>
        <div><span>Deliver by</span>{{ $paper['facts'][1]['value'] }}</div>
        <div><span>Total</span><b>{{ end($paper['sums'])['value'] }}</b></div>
    </div>
    @if ($error)<div class="note bad" role="alert">{{ $error }}</div>@endif

    @if ($kind === 'confirm' && $isDone)
        <div class="note ok" role="status">Thank you. {{ $paper['company'] }} has your confirmation{{ $order->supplier_reference ? " ({$order->supplier_reference})" : '' }}.</div>
    @elseif ($kind === 'confirm' && !$isOpen)
        <div class="note" role="status">This order is not open any more, so there is nothing to confirm.</div>
    @elseif ($kind === 'approve' && $step->status !== 'waiting')
        <div class="note {{ $step->status === 'approved' ? 'ok' : '' }}" role="status">{{ ['approved' => 'Approved. Whoever asked has been told.', 'rejected' => 'Rejected. It is a draft again and whoever asked has been told why.'][$step->status] ?? 'This request is not waiting any more.' }}</div>
    @endif

    <form method="post">
        <div class="wide">
            <table>
                <thead><tr><th>Product</th><th>{{ $kind === 'confirm' ? 'Your SKU' : 'SKU' }}</th><th class="r">Ordered</th><th class="r">Unit</th>@if ($kind === 'confirm' && $isOpen && !$isDone)<th>You can deliver</th><th>The rest on</th>@else<th class="r">Amount</th>@endif</tr></thead>
                <tbody>
                    @foreach ($order->items->sortBy([['position', 'asc'], ['id', 'asc']])->values() as $at => $item)
                        <tr>
                            <td>{{ $paper['lines'][$at]['name'] }}</td><td>{{ $paper['lines'][$at][$kind === 'confirm' ? 'supplier_sku' : 'sku'] }}</td><td class="r">{{ $paper['lines'][$at]['quantity'] }}</td><td class="r">{{ $paper['lines'][$at]['unit_cost'] }}</td>
                            @if ($kind === 'confirm' && $isOpen && !$isDone)
                                <td><input type="number" min="0" max="{{ $item->quantity }}" name="quantity[{{ $item->uuid }}]" value="{{ $item->quantity }}" aria-label="Units you can deliver"></td>
                                <td><input type="date" name="date[{{ $item->uuid }}]" aria-label="When the rest comes"></td>
                            @else
                                <td class="r">{{ $paper['lines'][$at]['amount'] }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($kind === 'confirm' && $isOpen && !$isDone)
            <label>Your reference<input name="reference" required maxlength="190" value="{{ request('reference') }}"></label>
            <label>Delivery date<input type="date" name="expected_at" value="{{ $order->expected_delivery_at?->format('Y-m-d') }}"></label>
            <div class="row"><button class="main">Confirm this order</button></div>
        @elseif ($kind === 'approve' && $step->status === 'waiting')
            @if ($step->message)<p class="muted">"{{ $step->message }}"</p>@endif
            <label>Reason, when you reject<select name="reason">@foreach ($reasons as $reason)<option value="{{ $reason }}">{{ ucfirst(str_replace('_', ' ', $reason)) }}</option>@endforeach</select></label>
            <label>Comment<textarea name="comment" rows="3"></textarea></label>
            <div class="row"><button class="main" name="answer" value="approve">Approve</button><button name="answer" value="reject">Reject</button></div>
        @endif
    </form>
@endif
</main>
</body>
</html>
