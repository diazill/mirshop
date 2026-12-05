<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;padding:24px;background:#f5f5f4;font-family:Arial,Helvetica,sans-serif;color:#1c1917;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:8px;">
        <tr>
            <td style="padding:32px;">
                <p style="margin:0 0 8px;font-size:14px;color:#57534e;">{{ $storeName }}</p>
                <h1 style="margin:0 0 16px;font-size:20px;">{{ $heading }}</h1>
                <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">Halo {{ $name }},</p>
                <p style="margin:0 0 24px;font-size:15px;line-height:1.5;">{{ $intro }}</p>
                <p style="margin:0 0 24px;">
                    <a href="{{ $url }}" style="display:inline-block;padding:12px 20px;background:#d97706;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:bold;">{{ $action }}</a>
                </p>
                <p style="margin:0 0 16px;font-size:13px;line-height:1.5;color:#57534e;">{{ $outro }}</p>
                <p style="margin:0;font-size:12px;line-height:1.5;color:#78716c;word-break:break-all;">Kalau tombol tidak bisa diklik, salin tautan ini ke browser:<br>{{ $url }}</p>
            </td>
        </tr>
    </table>
</body>
</html>
