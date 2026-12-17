<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $number ?? 'Order' }}</title>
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
@if ($state === 'gone')
    <h1>This link does not work</h1>
    <p class="muted">It may have been answered already, or it is too old. Reply to the email it came in and we will help you.</p>
@else
    <h1>A substitute on order {{ $number }}</h1>
    <p class="muted">{{ $company }}</p>
    @if ($error)<div class="note bad" role="alert">{{ $error }}</div>@endif
    @if ($state === 'agreed')
        <div class="note ok" role="status">Thank you. We will send {{ $units }} × {{ $offer }}.</div>
    @elseif ($state === 'declined')
        <div class="note" role="status">Thank you. {{ $units }} × {{ $original }} will follow when it is back in stock.</div>
    @else
        <div class="facts">
            <div><span>You ordered</span>{{ $units }} × {{ $original }}</div>
            <div><span>We can send</span><b>{{ $units }} × {{ $offer }}</b></div>
            <div><span>Price</span>The same</div>
        </div>
        <form method="post"><div class="row"><button class="main" name="answer" value="yes">Send the substitute</button><button name="answer" value="no">No, wait for what I ordered</button></div></form>
    @endif
@endif
</main>
</body>
</html>
