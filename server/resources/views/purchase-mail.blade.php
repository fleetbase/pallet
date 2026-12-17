<!doctype html>
<html>
<head><meta charset="utf-8"><title>{{ $title }}</title></head>
<body style="margin:0;padding:24px;font-family:Helvetica,Arial,sans-serif;font-size:14px;line-height:1.55;color:#0f172a">
    <div style="max-width:620px">
        <p style="margin:0 0 18px">{!! nl2br(e($text)) !!}</p>
        @if ($link)
            <p style="margin:0 0 18px"><a href="{{ $link['url'] }}" style="display:inline-block;padding:10px 16px;border-radius:6px;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:bold">{{ $link['label'] }}</a></p>
            <p style="margin:0;font-size:12px;color:#526077">Or open {{ $link['url'] }}</p>
        @endif
    </div>
</body>
</html>
