{{-- Récapitulatif d'un Maracana non publié (brouillon, en attente, échoué) : tout ce que l'organisateur a saisi,
     comme l'écran « Récapitulatif » de l'app, et le planning prévu calculé avec le même algorithme --}}
@php
    $card = 'background:#fff;border:1px solid #EDE5E0;border-radius:16px;padding:1rem 1.25rem';
    $title = 'font-size:12px;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#1B7A3E;margin-bottom:.6rem;display:flex;align-items:center;gap:.5rem';
    $row = 'display:flex;justify-content:space-between;gap:1rem;padding:.45rem 0;font-size:14px';
    $label = 'color:#6B7280';
    $value = 'font-weight:700;text-align:right';
    $step = fn (int $n) => '<span style="font-size:11px;font-weight:700;color:#6B7280;background:#F7F1ED;border-radius:20px;padding:.1rem .5rem;text-transform:none;letter-spacing:0">Étape ' . $n . '</span>';
    $c = $competition;
@endphp
<div style="display:flex;flex-direction:column;gap:1rem">

    @if (!empty($recap['missing_steps']))
        <div style="{{ $card }};background:#FFFBEB;border-color:#F59E0B;font-size:14px">
            <strong>Brouillon incomplet</strong> : étape(s) {{ implode(', ', $recap['missing_steps']) }} pas encore terminée(s) par l'organisateur.
        </div>
    @endif

    @if ($review)
        <div style="{{ $card }};display:flex;flex-wrap:wrap;gap:.5rem 2rem;font-size:14px;{{ $review['late'] ? 'border-color:#EF4444' : '' }}">
            @foreach ($review['rows'] as $k => $v)
                <div><span style="{{ $label }}">{{ $k }}</span> <strong style="{{ $review['late'] && $k === 'Répondre avant' ? 'color:#EF4444' : '' }}">{{ $v }}</strong></div>
            @endforeach
        </div>
    @endif

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1rem;align-items:start">
        {{-- Affiche en grand : c'est elle qui sera montrée à tout le monde --}}
        <div style="{{ $card }}">
            <div style="{{ $title }}">Affiche {!! $step(3) !!}</div>
            @if ($c->poster_url)
                <a href="{{ $c->poster_url }}" target="_blank" rel="noopener" title="Ouvrir l'affiche en taille réelle">
                    <img src="{{ $c->poster_url }}" alt="Affiche" style="width:100%;max-height:520px;object-fit:contain;border-radius:12px;background:#F7F1ED">
                </a>
                <div style="font-size:12px;color:#9CA3AF;margin-top:.4rem">Clique sur l'affiche pour l'ouvrir en taille réelle.</div>
            @else
                <div style="padding:2rem 1rem;text-align:center;color:#6B7280;background:#F7F1ED;border-radius:12px;font-size:14px">
                    Pas d'affiche : l'app affiche une bannière verte avec le nom du Maracana.
                </div>
            @endif
        </div>

        <div style="display:flex;flex-direction:column;gap:1rem">
            <div style="{{ $card }}">
                <div style="{{ $title }}">Infos générales {!! $step(1) !!}</div>
                @foreach ($recap['info'] as $k => $v)
                    <div style="{{ $row }};border-bottom:1px solid #F3EEEA"><span style="{{ $label }}">{{ $k }}</span><span style="{{ $value }}">{{ $v }}</span></div>
                @endforeach
                <div style="{{ $row }}"><span style="{{ $label }}">Fin estimée</span>
                    <span style="{{ $value }}">{{ $recap['forecast']['error'] ? '—' : $recap['forecast']['end_date'] . ' · ' . $recap['forecast']['total_matches'] . ' matchs' }}</span></div>
            </div>

            <div style="{{ $card }}">
                <div style="{{ $title }}">Équipes {!! $step(1) !!}</div>
                @foreach ($recap['teams'] as $k => $v)
                    <div style="{{ $row }};{{ !$loop->last ? 'border-bottom:1px solid #F3EEEA' : '' }}"><span style="{{ $label }}">{{ $k }}</span>
                        <span style="{{ $value }};{{ $k === 'Prix inscription' ? 'color:#1B7A3E' : '' }}">{{ $v }}</span></div>
                @endforeach
            </div>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:1rem;align-items:start">
        <div style="{{ $card }}">
            <div style="{{ $title }}">Planning {!! $step(2) !!}</div>
            @foreach ($recap['planning']['rows'] as $k => $v)
                <div style="{{ $row }};border-bottom:1px solid #F3EEEA"><span style="{{ $label }}">{{ $k }}</span><span style="{{ $value }}">{{ $v }}</span></div>
            @endforeach
            <div style="font-size:13px;color:#6B7280;margin:.6rem 0 .3rem">Créneaux horaires</div>
            @forelse ($recap['planning']['slots'] as $i => $slot)
                <div style="display:flex;align-items:center;gap:.6rem;padding:.25rem 0;font-size:14px">
                    <span style="width:22px;height:22px;border-radius:50%;background:#1B7A3E;color:#fff;font-size:11px;font-weight:800;display:inline-flex;align-items:center;justify-content:center">{{ $i + 1 }}</span>
                    <span style="color:#6B7280">Match {{ $i + 1 }}</span>
                    <span style="margin-left:auto;font-weight:700;color:#1B7A3E">{{ $slot }}</span>
                </div>
            @empty
                <div style="font-size:14px;color:#6B7280">Aucun créneau.</div>
            @endforelse
        </div>

        <div style="{{ $card }}">
            <div style="{{ $title }}">Récompenses {!! $step(3) !!}</div>
            @forelse ($recap['prizes'] as $prize)
                <div style="{{ $row }};border-bottom:1px solid #F3EEEA"><span style="{{ $label }}">{{ $prize['label'] }}</span>
                    <span style="{{ $value }};{{ $prize['highlight'] ? 'color:#D97706' : '' }}">{{ $prize['value'] }}</span></div>
            @empty
                <div style="font-size:14px;color:#6B7280;padding:.45rem 0">Aucune récompense saisie.</div>
            @endforelse
            @if ($recap['prize_notes'])
                <div style="font-size:13px;color:#6B7280;margin-top:.6rem">Détails</div>
                <div style="font-size:14px;white-space:pre-line">{{ $recap['prize_notes'] }}</div>
            @endif
        </div>
    </div>

    {{-- Planning prévu : même calcul que l'app (fin estimée) et que la génération réelle des matchs --}}
    <div style="{{ $card }}">
        <div style="{{ $title }}">Planning prévu</div>
        @if ($recap['forecast']['error'])
            <div style="font-size:14px;color:#6B7280">{{ $recap['forecast']['error'] }}</div>
        @else
            @php $f = $recap['forecast']; @endphp
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:.75rem;margin-bottom:1rem">
                @foreach (['Fin estimée' => $f['end_date'], 'Matchs' => $f['total_matches'], 'Jours de match' => $f['match_days']] as $k => $v)
                    <div style="border:1px solid #EDE5E0;border-radius:12px;padding:.75rem;text-align:center">
                        <div style="font-size:{{ is_int($v) ? '24px' : '15px' }};font-weight:800;color:#1B7A3E">{{ $v }}</div>
                        <div style="font-size:12px;color:#6B7280">{{ $k }}</div>
                    </div>
                @endforeach
            </div>

            @foreach ($f['phases'] as $phase)
                <div style="{{ $row }};border-bottom:1px solid #F3EEEA">
                    <span><strong>{{ $phase['label'] }}</strong> <span style="{{ $label }}">· {{ $phase['matches'] }} match{{ $phase['matches'] > 1 ? 's' : '' }}</span></span>
                    <span style="color:#111827">{{ $phase['dates'] }}</span>
                </div>
            @endforeach

            <details style="margin-top:.9rem">
                <summary style="cursor:pointer;font-size:14px;font-weight:700;color:#1B7A3E">Voir le calendrier jour par jour ({{ count($f['days']) }} jours)</summary>
                <table style="width:100%;border-collapse:collapse;font-size:13px;margin-top:.6rem">
                    <thead>
                        <tr style="text-align:left;color:#6B7280">
                            <th style="padding:.4rem .5rem;font-weight:600">Date</th>
                            <th style="padding:.4rem .5rem;font-weight:600">Phase</th>
                            <th style="padding:.4rem .5rem;font-weight:600">Heures</th>
                            <th style="padding:.4rem .5rem;font-weight:600;text-align:right">Matchs</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($f['days'] as $day)
                            <tr style="border-top:1px solid #F3EEEA">
                                <td style="padding:.4rem .5rem;font-weight:700;white-space:nowrap">{{ $day['date'] }}</td>
                                <td style="padding:.4rem .5rem">{{ $day['phase'] }}@if ($day['groups'])<span style="color:#6B7280"> · {{ $day['groups'] }}</span>@endif</td>
                                <td style="padding:.4rem .5rem;white-space:nowrap">{{ $day['times'] }}</td>
                                <td style="padding:.4rem .5rem;text-align:right">{{ $day['matches'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </details>
            <div style="font-size:12px;color:#9CA3AF;margin-top:.6rem">
                Prévision avec toutes les équipes inscrites. Les vrais matchs sont générés quand les inscriptions sont complètes.
            </div>
        @endif
    </div>
</div>
