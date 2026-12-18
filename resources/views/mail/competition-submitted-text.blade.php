@php($d = $details)
Bonjour {{ $adminName }},

@if ($d['refused'])
Un Maracana refusé a été corrigé et renvoyé ({{ $d['submission'] }}e envoi).
@elseif ($d['submission'] > 1)
Un Maracana retiré par son organisateur a été renvoyé : il attend ta validation.
@else
Un nouveau Maracana attend ta validation.
@endif

{{ $d['name'] }}
Organisateur : {{ $d['organizer'] }}@if ($d['phone']) · {{ $d['phone'] }}@endif

Lieu : {{ $d['location'] ?? '—' }}
Début : {{ $d['start_date'] ?? '—' }}
Équipes : {{ $d['max_teams'] }}
@if ($d['last_refusal'])
Dernier refus : {{ $d['last_refusal'] }}
@endif
@if ($d['due_at'])

Réponds avant le {{ $d['due_at'] }}.
@endif

Ouvrir le Maracana dans le tableau de bord : {{ $d['url'] }}
