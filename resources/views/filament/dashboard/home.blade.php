{{-- Accueil du tableau de bord, comme l'accueil de l'app : salutation, tuiles d'action, chiffres, à valider, alertes --}}
@php $h = $home; @endphp
<x-filament-widgets::widget>
    <div wire:poll.60s style="display:flex;flex-direction:column;gap:1.25rem">

        {{-- Salutation : rond de l'initiale avec anneau vert clair, « Bonjour » / « Bonsoir », nom --}}
        <div style="display:flex;align-items:center;gap:.9rem">
            <div style="width:46px;height:46px;border-radius:50%;background:var(--mrc-primary);box-shadow:0 0 0 3px var(--mrc-ring);display:flex;align-items:center;justify-content:center;color:#fff;font-size:20px;font-weight:700;flex-shrink:0">{{ $h['initial'] }}</div>
            <div style="flex:1;min-width:0">
                <div style="font-size:20px;font-weight:700;color:var(--mrc-text)">{{ $h['greeting'] }}</div>
                <div style="font-size:14px;color:var(--mrc-text-2)">{{ $h['name'] }}</div>
            </div>
            @if ($h['role'])
                <span style="background:var(--mrc-primary-light);color:var(--mrc-primary);border-radius:20px;padding:.35rem .8rem;font-size:12px;font-weight:700;white-space:nowrap">{{ $h['role'] }}</span>
            @endif
        </div>

        {{-- Deux tuiles d'action côte à côte (principale pleine, secondaire vert pâle), coins 22 --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:.75rem">
            @foreach ($h['tiles'] as $tile)
                <a href="{{ $tile['url'] }}" style="display:flex;align-items:center;gap:.9rem;padding:1.1rem 1.25rem;border-radius:22px;text-decoration:none;
                    {{ $tile['primary'] ? 'background:var(--mrc-primary);color:#fff' : 'background:var(--mrc-primary-light);color:var(--mrc-primary);border:1px solid var(--mrc-primary)' }}">
                    <span style="width:44px;height:44px;border-radius:14px;display:flex;align-items:center;justify-content:center;flex-shrink:0;{{ $tile['primary'] ? 'background:rgba(255,255,255,.16)' : 'background:var(--mrc-card)' }}">
                        {{ svg($tile['icon'], '', ['style' => 'width:30px;height:30px']) }}
                    </span>
                    <span style="flex:1;font-size:15px;font-weight:700">{{ $tile['label'] }}</span>
                    <span style="font-size:24px;font-weight:800">{{ $tile['count'] }}</span>
                </a>
            @endforeach
        </div>

        {{-- Alertes restantes (système pour le principal, signalements…), seulement s'il y en a --}}
        @if (!empty($h['alerts']))
            <div class="mrc-card" style="padding:.85rem 1.1rem;display:flex;flex-direction:column;gap:.45rem">
                @foreach ($h['alerts'] as $alert)
                    @php $color = ['danger' => '#EF4444', 'warning' => '#D97706', 'info' => 'var(--mrc-text-2)'][$alert['level']] ?? 'var(--mrc-text-2)'; @endphp
                    <div style="display:flex;align-items:flex-start;gap:.6rem;font-size:14px">
                        <span style="width:8px;height:8px;border-radius:50%;background:{{ $color }};margin-top:.4rem;flex-shrink:0"></span>
                        @if ($alert['url'])
                            <a href="{{ $alert['url'] }}" style="color:var(--mrc-text);text-decoration:none">{{ $alert['message'] }} <span style="color:var(--mrc-primary);font-weight:700">Voir</span></a>
                        @else
                            <span style="color:var(--mrc-text)">{{ $alert['message'] }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        {{-- Chiffres clés : peu nombreux, cliquables --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:.75rem">
            @foreach ($h['figures'] as $figure)
                <a href="{{ $figure['url'] }}" class="mrc-card" style="display:flex;align-items:center;gap:.75rem;padding:.9rem 1rem;text-decoration:none">
                    {{ svg($figure['icon'], '', ['style' => 'width:34px;height:34px;flex-shrink:0']) }}
                    <span>
                        <span style="display:block;font-size:22px;font-weight:800;color:var(--mrc-text);line-height:1.1">{{ $figure['value'] }}</span>
                        <span style="display:block;font-size:12px;color:var(--mrc-text-2)">{{ $figure['label'] }}</span>
                    </span>
                </a>
            @endforeach
        </div>

        {{-- À valider : les plus urgents d'abord --}}
        <div class="mrc-card" style="padding:1rem 1.25rem">
            <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:.5rem">
                <span style="font-size:17px;font-weight:800;color:var(--mrc-text)">À valider</span>
                @if ($h['to_review_count'] > count($h['to_review']))
                    <a href="{{ $h['to_review_url'] }}" style="font-size:13px;font-weight:700;color:var(--mrc-primary);text-decoration:none">Tout voir ({{ $h['to_review_count'] }})</a>
                @endif
            </div>

            @forelse ($h['to_review'] as $item)
                <a href="{{ $item['url'] }}" style="display:flex;align-items:center;gap:.9rem;padding:.7rem 0;text-decoration:none;{{ !$loop->last ? 'border-bottom:1px solid var(--mrc-divider)' : '' }}">
                    @if ($item['poster'])
                        <img src="{{ $item['poster'] }}" alt="" style="width:56px;height:56px;border-radius:12px;object-fit:cover;flex-shrink:0">
                    @else
                        <span style="width:56px;height:56px;border-radius:12px;flex-shrink:0;background:linear-gradient(135deg,#145C2E,#1B3A2D);color:#fff;font-weight:900;font-size:11px;display:flex;align-items:center;justify-content:center;text-align:center;padding:.25rem;line-height:1.05;overflow:hidden">{{ mb_strtoupper(mb_substr($item['name'], 0, 18)) }}</span>
                    @endif
                    <span style="flex:1;min-width:0">
                        <span style="display:block;font-size:15px;font-weight:700;color:var(--mrc-text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">
                            {{ $item['name'] }}
                            @if ($item['resubmit'])<span style="font-size:11px;font-weight:700;color:var(--mrc-text-2);margin-left:.35rem">renvoi</span>@endif
                        </span>
                        <span style="display:block;font-size:12px;color:var(--mrc-text-2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $item['details'] }}</span>
                    </span>
                    @if ($item['late'])
                        {!! \App\Filament\Support\Ui::pill('EN RETARD', '#EF4444')->toHtml() !!}
                    @else
                        <span style="font-size:12px;color:var(--mrc-text-2);text-align:right;white-space:nowrap">Répondre avant<br><strong style="color:var(--mrc-text)">{{ $item['due'] }}</strong></span>
                    @endif
                    {{ svg('mrc-ui-chevron-droite', '', ['style' => 'width:18px;height:18px;flex-shrink:0;color:var(--mrc-hint)']) }}
                </a>
            @empty
                <div style="display:flex;align-items:center;gap:.75rem;padding:.9rem 0;color:var(--mrc-text-2);font-size:14px">
                    {{ svg('mrc-succes', '', ['style' => 'width:34px;height:34px;flex-shrink:0']) }}
                    Aucun Maracana à valider : tout est à jour.
                </div>
            @endforelse
        </div>
    </div>
</x-filament-widgets::widget>
