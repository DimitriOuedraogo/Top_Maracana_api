{{-- En-tête de la fiche Maracana, comme une carte de tournoi de l'app : affiche, nom, statut, infos, organisateur --}}
@php
    use App\Filament\Support\Ui;
    use App\Support\Money;
    $c = $competition;
@endphp
<div style="display:flex;gap:1.25rem;align-items:stretch;flex-wrap:wrap;background:#fff;border:1px solid #E5E7EB;border-radius:16px;box-shadow:0 4px 12px rgba(0,0,0,.06);padding:1rem">
    @if ($c->poster_url)
        <img src="{{ $c->poster_url }}" alt="Affiche" style="width:260px;max-width:100%;height:150px;object-fit:cover;border-radius:12px;flex-shrink:0">
    @else
        <div style="width:260px;max-width:100%;height:150px;border-radius:12px;flex-shrink:0;background:linear-gradient(135deg,#145C2E,#1B3A2D);display:flex;align-items:center;justify-content:center;padding:1rem">
            <span style="color:#fff;font-weight:900;font-size:20px;text-align:center;line-height:1.1">{{ mb_strtoupper($c->name) }}</span>
        </div>
    @endif

    <div style="flex:1;min-width:260px;display:flex;flex-direction:column;gap:.45rem">
        <div class="mrc-overline" style="color:#1B7A3E">Maracana</div>
        <div style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap">
            <span style="font-size:22px;font-weight:800;line-height:1.15">{{ $c->name }}</span>
            {!! Ui::competitionStatus($c->status, $c->suspended_at !== null, $c->hidden_at !== null)->toHtml() !!}
            @if ($c->is_verified)
                {!! Ui::pill('VÉRIFIÉ', '#3B82F6')->toHtml() !!}
            @endif
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:.35rem 1.25rem;font-size:13px;color:#6B7280">
            <span>📍 {{ $c->location }}</span>
            <span>📅 {{ $c->start_date?->format('d/m/Y') }}{{ $c->end_date ? ' — ' . $c->end_date->format('d/m/Y') : '' }}</span>
            <span>👥 {{ $c->isPublished() ? $approved . ' / ' : '' }}{{ $c->max_teams }} équipes</span>
            <span style="color:#1B7A3E;font-weight:700">{{ Money::fcfa($c->registration_fee) }}</span>
        </div>
        @if ($c->suspended_at)
            <div style="font-size:13px;color:#EF4444;font-weight:600">Suspendu : {{ $c->suspended_reason }}</div>
        @endif
        @if ($c->hidden_at)
            <div style="font-size:13px;color:#111827;font-weight:600">Masqué : {{ $c->hidden_reason }}</div>
        @endif
        <div style="margin-top:auto;padding-top:.5rem;border-top:1px solid #E5E7EB;font-size:13px">
            Organisé par
            @if ($organizerUrl)
                <a href="{{ $organizerUrl }}" style="color:#1B7A3E;font-weight:700">{{ $c->organizer?->name }}</a>
            @else
                <strong>{{ $c->organizer?->name }}</strong>
            @endif
            <span style="color:#6B7280;white-space:nowrap">· {{ Ui::phone($c->organizer?->phone) }}</span>
        </div>
    </div>
</div>
