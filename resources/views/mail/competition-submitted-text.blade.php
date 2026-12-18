@php($d = $details)
Bonjour {{ $adminName }},

@if ($d['submission'] > 1)
Un Maracana refusé a été corrigé et renvoyé ({{ $d['submission'] }}e envoi).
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

Ouvrir la fiche : {{ $d['url'] }}
