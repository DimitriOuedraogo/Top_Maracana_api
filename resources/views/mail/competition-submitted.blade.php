@php($d = $details)
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $d['name'] }}</title>
</head>
<body style="margin:0;padding:0;background:#FDF7F4;font-family:Arial,Helvetica,sans-serif;color:#111827">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#FDF7F4;padding:24px 12px">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px">
                <tr>
                    <td style="padding:0 4px 16px;font-size:15px;font-weight:bold;color:#1B7A3E">Top Maracana</td>
                </tr>
                <tr>
                    <td style="background:#FFFFFF;border:1px solid #EDE5E0;border-radius:16px;padding:24px">
                        <p style="margin:0 0 4px;font-size:15px">Bonjour {{ $adminName }},</p>
                        <p style="margin:0 0 20px;font-size:15px;color:#6B7280">
                            @if ($d['refused'])
                                Un Maracana refusé a été corrigé et renvoyé ({{ $d['submission'] }}<sup>e</sup> envoi).
                            @elseif ($d['submission'] > 1)
                                Un Maracana retiré par son organisateur a été renvoyé : il attend ta validation.
                            @else
                                Un nouveau Maracana attend ta validation.
                            @endif
                        </p>

                        <p style="margin:0 0 16px;font-size:20px;font-weight:bold">{{ $d['name'] }}</p>

                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px">
                            <tr><td style="padding:6px 0;color:#6B7280;width:120px">Organisateur</td><td style="padding:6px 0">{{ $d['organizer'] }}@if ($d['phone']) · {{ $d['phone'] }}@endif</td></tr>
                            <tr><td style="padding:6px 0;color:#6B7280">Lieu</td><td style="padding:6px 0">{{ $d['location'] ?? '—' }}</td></tr>
                            <tr><td style="padding:6px 0;color:#6B7280">Début</td><td style="padding:6px 0">{{ $d['start_date'] ?? '—' }}</td></tr>
                            <tr><td style="padding:6px 0;color:#6B7280">Équipes</td><td style="padding:6px 0">{{ $d['max_teams'] }}</td></tr>
                            @if ($d['last_refusal'])
                                <tr><td style="padding:6px 0;color:#6B7280;vertical-align:top">Dernier refus</td><td style="padding:6px 0">{{ $d['last_refusal'] }}</td></tr>
                            @endif
                        </table>

                        @if ($d['due_at'])
                            <p style="margin:20px 0 0;padding:12px 14px;background:#F7F1ED;border-radius:12px;font-size:14px">
                                Réponds avant le <strong>{{ $d['due_at'] }}</strong>.
                            </p>
                        @endif

                        <p style="margin:24px 0 0">
                            <a href="{{ $d['url'] }}" style="display:inline-block;background:#1B7A3E;color:#FFFFFF;text-decoration:none;font-weight:bold;font-size:15px;padding:12px 22px;border-radius:12px">Ouvrir le Maracana dans le tableau de bord</a>
                        </p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:16px 4px 0;font-size:12px;color:#9CA3AF">
                        Tu reçois cet e-mail car tu valides les Maracanas sur le tableau de bord Top Maracana.
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
