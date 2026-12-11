<!DOCTYPE html>
<html>
<body style="font-family:Inter,sans-serif;background:#09090b;color:#f4f4f5;padding:40px 20px;margin:0">
<div style="max-width:560px;margin:0 auto;background:#111113;border:1px solid #27272a;border-radius:12px;padding:32px">
    <p style="color:#a1a1aa;font-size:14px;margin:0 0 16px">Hi {{ $user->display_name ?: $user->name }},</p>

    <div style="font-size:14px;line-height:1.7;color:#d4d4d8;white-space:pre-wrap">{{ $body }}</div>

    <div style="border-top:1px solid #27272a;margin-top:24px;padding-top:16px">
        <p style="color:#52525b;font-size:12px;margin:0">This message was sent to you by the {{ $appName }} team.</p>
    </div>
</div>
</body>
</html>
