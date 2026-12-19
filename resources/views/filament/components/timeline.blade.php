{{-- Historique (frise) : $events = Timeline::competition() ou Timeline::team() --}}
@php
    $colors = ['success' => 'var(--mrc-primary)', 'primary' => 'var(--mrc-primary)', 'info' => 'var(--mrc-text-2)', 'gray' => 'var(--mrc-text-2)', 'warning' => '#B45309', 'danger' => '#EF4444'];
@endphp
<div style="display:flex;flex-direction:column">
    @forelse ($events as $event)
        <div style="display:flex;gap:.75rem;padding:.45rem 0;border-bottom:1px solid var(--mrc-border)">
            <x-filament::icon :icon="$event['icon']" style="width:1.25rem;height:1.25rem;flex-shrink:0;color:{{ $colors[$event['color']] ?? 'var(--mrc-text-2)' }}" />
            <span style="flex:1;font-size:13px">{{ $event['text'] }}</span>
            <span style="font-size:12px;color:var(--mrc-text-2);white-space:nowrap">{{ $event['at']->format('d/m/Y H:i') }}</span>
        </div>
    @empty
        <p style="color:var(--mrc-text-2)">Aucun événement.</p>
    @endforelse
</div>
