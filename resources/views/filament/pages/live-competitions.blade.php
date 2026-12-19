@php use App\Filament\Support\Ui; use App\Support\MatchPresenter; @endphp
<x-filament-panels::page>
    <div wire:poll.10s style="display:flex;flex-direction:column;gap:1rem">
        @forelse ($competitions as $competition)
            <div style="background:var(--mrc-card);border:1px solid var(--mrc-border);border-radius:16px;box-shadow:var(--mrc-shadow);overflow:hidden">
                {{-- En-tête vert foncé, comme les cartes « en cours » du tableau de bord de l'app --}}
                <div style="background:#1B3A2D;color:#fff;padding:.8rem 1.1rem;display:flex;align-items:center;gap:.75rem;flex-wrap:wrap">
                    <a href="{{ $url($competition) }}" style="font-weight:800;font-size:16px;color:#fff;text-decoration:none;flex:1">{{ $competition->name }}</a>
                    @if ($liveMode && $competition->live_count)
                        {!! Ui::pill($competition->live_count . ' EN DIRECT', '#EF4444')->toHtml() !!}
                    @endif
                    @if ($competition->late_count)
                        {!! Ui::pill($competition->late_count . ' RÉSULTAT' . ($competition->late_count > 1 ? 'S' : '') . ' À SAISIR', '#F59E0B')->toHtml() !!}
                    @endif
                    {!! Ui::competitionStatus($competition->status, $competition->suspended_at !== null)->toHtml() !!}
                </div>
                <div style="padding:.35rem 1.1rem .2rem;font-size:12px;color:var(--mrc-text-2)">
                    {{ $competition->location }} · organisé par {{ $competition->organizer?->name }} {{ Ui::phone($competition->organizer?->phone) }}
                </div>

                <div style="padding:.25rem 1.1rem .9rem">
                    @forelse ($competition->matches as $match)
                        @php
                            $score = in_array($match->status, ['ongoing', 'played'], true) ? MatchPresenter::score($match) : null;
                            $live = $match->status === 'ongoing';
                            $late = Ui::isLate($match);
                            $otherDay = $match->match_date && $match->match_date->toDateString() !== $today;
                            $border = $live ? 'border:1.5px solid #EF4444;background:var(--mrc-danger-bg)' : ($late ? 'border:1.5px solid #F59E0B;background:var(--mrc-warning-bg)' : 'border:1px solid var(--mrc-border)');
                        @endphp
                        <div style="display:flex;align-items:center;gap:.6rem;padding:.55rem .6rem;margin-top:.4rem;border-radius:12px;{{ $border }}">
                            <span style="width:3.4rem;font-size:12px;color:var(--mrc-text-2);font-weight:700;line-height:1.2">
                                @if ($otherDay)<span style="display:block;font-size:11px;color:#B45309">{{ $match->match_date->format('d/m') }}</span>@endif
                                {{ $match->match_time ? substr($match->match_time, 0, 5) : '--:--' }}
                            </span>
                            <div style="flex:1;display:flex;align-items:center;justify-content:flex-end;gap:.45rem;min-width:0">
                                <span style="font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $match->homeTeam?->name }}</span>
                                <img src="{{ Ui::teamAvatarUrl($match->homeTeam) }}" style="width:26px;height:26px;border-radius:50%;object-fit:cover" alt="">
                            </div>
                            <span style="min-width:3.5rem;text-align:center;font-weight:900;font-size:18px">{{ $score ? $score['home'] . ' - ' . $score['away'] : 'vs' }}</span>
                            <div style="flex:1;display:flex;align-items:center;gap:.45rem;min-width:0">
                                <img src="{{ Ui::teamAvatarUrl($match->awayTeam) }}" style="width:26px;height:26px;border-radius:50%;object-fit:cover" alt="">
                                <span style="font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $match->awayTeam?->name }}</span>
                            </div>
                            <span style="width:11rem;text-align:right">{!! Ui::matchStatus($match)->toHtml() !!}</span>
                        </div>
                    @empty
                        <p style="font-size:13px;color:var(--mrc-text-2);margin-top:.5rem">Pas de match aujourd'hui.</p>
                    @endforelse

                    @if ($upcoming = $next->get($competition->id))
                        <div style="margin-top:.6rem;font-size:12px;color:var(--mrc-primary);font-weight:700">
                            PROCHAIN MATCH · {{ $upcoming->match_date->locale('fr')->isoFormat('ddd D MMM') }} {{ substr($upcoming->match_time, 0, 5) }} ·
                            {{ $upcoming->homeTeam?->name }} vs {{ $upcoming->awayTeam?->name }}
                        </div>
                    @endif
                </div>
            </div>
        @empty
            <x-filament::section>
                <p style="color:var(--mrc-text-2)">Aucun Maracana en cours pour l'instant.</p>
            </x-filament::section>
        @endforelse
    </div>
</x-filament-panels::page>
