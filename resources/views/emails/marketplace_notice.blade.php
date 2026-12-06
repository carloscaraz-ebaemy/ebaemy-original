<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif;color:#111827">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f3f4f6;padding:24px 12px">
<tr><td align="center">
<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border-radius:12px;overflow:hidden">
    <tr><td style="background:#0f8a82;padding:16px 24px;color:#fff;font-weight:700;font-size:16px">ebaemy Marketplace</td></tr>
    <tr><td style="padding:24px">
        <h1 style="margin:0 0 12px;font-size:20px;line-height:1.3">{{ $title }}</h1>
        @foreach($lines as $line)
            <p style="margin:0 0 10px;font-size:15px;line-height:1.5;color:#374151">{!! nl2br(e($line)) !!}</p>
        @endforeach
        @if($ctaUrl)
            <p style="margin:20px 0 8px">
                <a href="{{ $ctaUrl }}" style="display:inline-block;padding:12px 28px;background:#0f8a82;color:#fff;text-decoration:none;border-radius:8px;font-weight:600;font-size:14px">{{ $ctaText ?: 'Abrir' }}</a>
            </p>
            <p style="margin:0;font-size:11px;color:#6b7280;word-break:break-all">{{ $ctaUrl }}</p>
        @endif
        @if($footnote)
            <p style="margin:20px 0 0;font-size:12px;color:#6b7280;line-height:1.5">{{ $footnote }}</p>
        @endif
    </td></tr>
    <tr><td style="padding:12px 24px;background:#f9fafb;font-size:11px;color:#9ca3af">ebaemy.com · Si no esperabas este correo, ignóralo.</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
