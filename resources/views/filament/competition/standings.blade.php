{{-- Onglet Groupes : classement de chaque groupe (mêmes chiffres que l'app, calculés par GroupStandings) --}}
@php use App\Filament\Support\Ui; @endphp
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(420px,1fr));gap:1rem">
    @forelse ($groups as $group)
        <div style="border:1px solid #E5E7EB;border-radius:16px;overflow:hidden;background:#fff">
            <div style="padding:.6rem 1rem;background:#E8F5EE;font-weight:800;color:#1B7A3E">Groupe {{ $group['name'] }}</div>
            <table style="width:100%;border-collapse:collapse;font-size:13px">
                <thead>
                    <tr style="color:#6B7280;font-size:11px;text-transform:uppercase;letter-spacing:.5px">
                        <th style="text-align:left;padding:.45rem 1rem">Équipe</th>
                        @foreach (['J', 'G', 'N', 'P', 'BP', 'BC', 'Diff', 'Pts'] as $h)<th style="padding:.45rem .3rem;text-align:center">{{ $h }}</th>@endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($group['teams'] as $i => $team)
                        <tr style="border-top:1px solid #E5E7EB;{{ $i < 2 ? 'background:#F9FAFB' : '' }}">
                            <td style="padding:.45rem 1rem">
                                <div style="display:flex;align-items:center;gap:.5rem">
                                    <span style="width:1rem;color:{{ $i < 2 ? '#1B7A3E' : '#6B7280' }};font-weight:700">{{ $i + 1 }}</span>
                                    <img src="{{ Ui::teamAvatarUrl($team) }}" style="width:24px;height:24px;border-radius:50%;object-fit:cover" alt="">
                                    <span style="font-weight:700">{{ $team->name }}</span>
                                </div>
                            </td>
                            @foreach (['played', 'win', 'draws', 'losses', 'goals_for', 'goals_against', 'goal_difference'] as $col)
                                <td style="text-align:center;padding:.45rem .3rem">{{ $team->pivot->$col }}</td>
                            @endforeach
                            <td style="text-align:center;padding:.45rem .3rem;font-weight:800;color:#1B7A3E">{{ $team->pivot->points }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @empty
        <p style="color:#6B7280">Les groupes seront tirés au lancement du tournoi.</p>
    @endforelse
</div>
<p style="font-size:12px;color:#6B7280;margin-top:.5rem">En vert : les 2 premiers, qualifiés pour la phase finale.</p>
