{{-- Onglet Phase finale : tableau par tours, comme dans l'app (vainqueur en gras, tirs au but entre parenthèses) --}}
@php use App\Filament\Support\Ui; @endphp
@if (empty($rounds))
    <p style="color:var(--mrc-text-2)">La phase finale sera programmée à la fin des matchs de groupe.</p>
@else
    <div style="display:flex;gap:1.5rem;overflow-x:auto;padding-bottom:.5rem">
        @foreach ($rounds as $round)
            <div style="min-width:240px;display:flex;flex-direction:column;justify-content:space-around;gap:1rem">
                <div style="text-align:center;font-size:12px;font-weight:700;color:var(--mrc-primary);letter-spacing:.8px">{{ $round['label'] }}</div>
                @foreach ($round['matches'] as $item)
                    @php $m = $item['match']; @endphp
                    <div style="border:1.5px solid var(--mrc-primary);border-radius:12px;background:var(--mrc-card);overflow:hidden">
                        @foreach ([['home', $m->homeTeam], ['away', $m->awayTeam]] as [$side, $team])
                            @php $lost = $item['winner'] && $item['winner'] !== $side; @endphp
                            <div style="display:flex;align-items:center;gap:.5rem;padding:.5rem .7rem;{{ $side === 'away' ? 'border-top:1px solid var(--mrc-border)' : '' }};{{ $lost ? 'opacity:.55' : '' }}">
                                <img src="{{ Ui::teamAvatarUrl($team) }}" style="width:22px;height:22px;border-radius:50%;object-fit:cover" alt="">
                                <span style="flex:1;font-weight:{{ $item['winner'] === $side ? 800 : 600 }};font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">{{ $team?->name }}</span>
                                <span style="font-weight:800;font-size:13px">
                                    {{ $item['score'] ? $item['score'][$side] : '' }}@if ($item['penalties']) ({{ $item['penalties'][$side] }})@endif
                                </span>
                            </div>
                        @endforeach
                        <div style="padding:.25rem .7rem;background:var(--mrc-surface);border-top:1px solid var(--mrc-border);display:flex;justify-content:space-between;font-size:11px;color:var(--mrc-text-2)">
                            <span>{{ $m->match_date?->format('d/m') ?? 'Date à fixer' }} {{ $m->match_time ? substr($m->match_time, 0, 5) : '' }}</span>
                            {!! Ui::matchStatus($m)->toHtml() !!}
                        </div>
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>
@endif
