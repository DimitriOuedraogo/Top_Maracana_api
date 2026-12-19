@php($l = $letter)
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light dark">
    <meta name="supported-color-schemes" content="light dark">
    <title>{{ $l['subject'] }}</title>
    <style>
        @media (max-width: 600px) {
            .wrap { padding: 16px 8px !important; }
            .card { padding: 24px 20px !important; border-radius: 16px !important; }
            .btn { display: block !important; text-align: center !important; }
        }
        @media (prefers-color-scheme: dark) {
            .bg { background: #080607 !important; }
            .card { background: #1E1B16 !important; border-color: #2E2A24 !important; }
            .text { color: #F3EEE9 !important; }
            .muted { color: #A8A29E !important; }
            .box { background: #2A2620 !important; }
        }
    </style>
</head>
<body class="bg" style="margin:0;padding:0;background:#FDF7F4;-webkit-text-size-adjust:100%">
{{-- Aperçu dans la liste des e-mails : la première phrase --}}
<div style="display:none;max-height:0;overflow:hidden;opacity:0">{{ $l['lines'][0] ?? $l['title'] }}</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="bg" style="background:#FDF7F4">
    <tr>
        <td align="center" class="wrap" style="padding:32px 16px">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;font-family:Arial,Helvetica,sans-serif">
                <tr>
                    <td style="padding:0 4px 16px;font-size:16px;font-weight:bold;color:#1B7A3E;letter-spacing:.2px">Top Maracana</td>
                </tr>
                <tr>
                    <td class="card" style="background:#FFFFFF;border:1px solid #EFE7E1;border-radius:20px;padding:32px 28px">
                        <h1 class="text" style="margin:0 0 20px;font-size:20px;line-height:28px;font-weight:bold;color:{{ $l['tone'] === 'danger' ? '#B91C1C' : '#1C1917' }}">{{ $l['title'] }}</h1>

                        @if ($l['name'])
                            <p class="text" style="margin:0 0 12px;font-size:16px;line-height:24px;color:#1C1917">Salut {{ $l['name'] }},</p>
                        @endif

                        @foreach ($l['lines'] as $line)
                            <p class="text" style="margin:0 0 12px;font-size:16px;line-height:24px;color:#1C1917">{{ $line }}</p>
                        @endforeach

                        @if ($l['code'])
                            <p class="box text" style="margin:20px 0;padding:18px 0;background:#F7F1ED;border-radius:14px;text-align:center;font-size:32px;line-height:36px;font-weight:bold;letter-spacing:8px;text-indent:8px;color:#1C1917">{{ $l['code'] }}</p>
                        @endif

                        @if ($l['details'])
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="box" style="margin:20px 0 8px;background:#F7F1ED;border-radius:14px">
                                <tr><td style="padding:8px 16px">
                                    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                        @foreach ($l['details'] as $label => $value)
                                            <tr>
                                                <td class="muted" valign="top" width="1%" style="padding:8px 16px 8px 0;font-size:14px;line-height:20px;color:#78716C;white-space:nowrap">{{ $label }}</td>
                                                <td class="text" valign="top" style="padding:8px 0;font-size:14px;line-height:20px;color:#1C1917;font-weight:bold">{{ $value }}</td>
                                            </tr>
                                        @endforeach
                                    </table>
                                </td></tr>
                            </table>
                        @endif

                        @if ($l['action'])
                            <p style="margin:24px 0 4px">
                                <a href="{{ $l['action']['url'] }}" class="btn" style="display:inline-block;background:#1B7A3E;color:#FFFFFF;text-decoration:none;font-weight:bold;font-size:16px;line-height:20px;padding:14px 24px;border-radius:14px">{{ $l['action']['label'] }}</a>
                            </p>
                        @endif

                        <p class="muted" style="margin:24px 0 0;font-size:14px;line-height:20px;color:#78716C">L'équipe Top Maracana</p>
                    </td>
                </tr>
                @if ($l['footer'])
                    <tr>
                        <td class="muted" style="padding:16px 4px 0;font-size:12px;line-height:18px;color:#A8A29E">{{ $l['footer'] }}</td>
                    </tr>
                @endif
            </table>
        </td>
    </tr>
</table>
</body>
</html>
