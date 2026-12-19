{{-- Onglet Aperçu : palmarès et statistiques, comme les écrans « Aperçu » et « Statistiques » de l'app --}}
@php use App\Filament\Support\Ui; @endphp
<div style="display:flex;flex-direction:column;gap:1.25rem">
    @if (!empty($honours))
        <div style="border:1px solid var(--mrc-text);border-radius:16px;padding:1rem 1.25rem">
            <div class="mrc-overline" style="margin-bottom:.5rem">Palmarès</div>
            @foreach ($honours as $honour)
                <div style="display:flex;align-items:center;gap:.9rem;padding:.6rem 0;{{ !$loop->last ? 'border-bottom:1px solid var(--mrc-border)' : '' }}">
                    <span style="font-size:1.4rem;width:2rem;text-align:center">{{ $honour['icon'] }}</span>
                    <div style="flex:1">
                        <div style="font-size:12px;color:var(--mrc-text-2)">{{ $honour['title'] }}</div>
                        <div style="font-weight:800;font-size:{{ $loop->first ? '18px' : '15px' }}">{{ $honour['name'] }}</div>
                        @if ($honour['detail'])<div style="font-size:12px;color:var(--mrc-text-2)">{{ $honour['detail'] }}</div>@endif
                    </div>
                    @if ($honour['prize'])<span style="font-weight:700;color:var(--mrc-primary);font-size:13px;text-align:right">{{ $honour['prize'] }}</span>@endif
                </div>
            @endforeach
        </div>
    @endif

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:.75rem">
        @foreach ($stats['tiles'] as $tile)
            <div style="border:1px solid var(--mrc-border);border-radius:16px;padding:1rem;text-align:center;background:var(--mrc-card)">
                <div style="font-size:26px;font-weight:800;color:var(--mrc-primary)">{{ $tile['value'] }}</div>
                <div style="font-size:12px;color:var(--mrc-text-2)">{{ $tile['label'] }}</div>
            </div>
        @endforeach
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:1.25rem">
        <div>
            <div class="mrc-overline" style="margin-bottom:.4rem">Les équipes</div>
            @foreach ([['Meilleure attaque', $stats['attack']], ['Meilleure défense', $stats['defense']]] as [$label, $item])
                @if ($item)
                    <div style="display:flex;align-items:center;gap:.75rem;padding:.55rem 0;border-bottom:1px solid var(--mrc-border)">
                        <img src="{{ Ui::teamAvatarUrl($item['team']) }}" style="width:36px;height:36px;border-radius:50%;object-fit:cover" alt="">
                        <div>
                            <div style="font-size:12px;color:var(--mrc-text-2)">{{ $label }}</div>
                            <div style="font-weight:800">{{ $item['team']->name }}</div>
                            <div style="font-size:12px;color:var(--mrc-text-2)">{{ $item['text'] }}</div>
                        </div>
                    </div>
                @endif
            @endforeach
            @if ($stats['biggest'])
                <div style="padding:.55rem 0">
                    <div style="font-size:12px;color:var(--mrc-text-2)">Plus large victoire</div>
                    <div style="font-weight:800">{{ $stats['biggest'] }}</div>
                </div>
            @endif
        </div>

        <div>
            <div class="mrc-overline" style="margin-bottom:.4rem">Meilleurs buteurs</div>
            @forelse ($stats['scorers'] as $i => $scorer)
                <div style="display:flex;align-items:center;gap:.75rem;padding:.45rem 0;border-bottom:1px solid var(--mrc-border)">
                    <span style="width:1.25rem;color:var(--mrc-text-2);font-weight:700">{{ $i + 1 }}</span>
                    <img src="{{ $scorer['team']['logo'] ?: Ui::teamAvatarUrl(new \App\Models\Team(['name' => $scorer['team']['name']])) }}" style="width:28px;height:28px;border-radius:50%;object-fit:cover" alt="">
                    <div style="flex:1">
                        <div style="font-weight:700">{{ $scorer['player']['full_name'] }}</div>
                        <div style="font-size:12px;color:var(--mrc-text-2)">{{ $scorer['team']['name'] }}</div>
                    </div>
                    <span style="font-weight:800">{{ $scorer['goals'] }} buts</span>
                </div>
            @empty
                <p style="color:var(--mrc-text-2);font-size:13px">Aucun but marqué pour l'instant.</p>
            @endforelse
        </div>
    </div>
</div>
