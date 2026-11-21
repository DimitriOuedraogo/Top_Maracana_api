{{-- Historique (frise) : $events = Timeline::competition() ou Timeline::team() --}}
@php
    $colors = ['success' => '#1B7A3E', 'primary' => '#1B7A3E', 'info' => '#3B82F6', 'gray' => '#6B7280', 'warning' => '#B45309', 'danger' => '#EF4444'];
@endphp
<div style="display:flex;flex-direction:column">
    @forelse ($events as $event)
        <div style="display:flex;gap:.75rem;padding:.45rem 0;border-bottom:1px solid #E5E7EB">
            <x-filament::icon :icon="$event['icon']" style="width:1.25rem;height:1.25rem;flex-shrink:0;color:{{ $colors[$event['color']] ?? '#6B7280' }}" />
            <span style="flex:1;font-size:13px">{{ $event['text'] }}</span>
            <span style="font-size:12px;color:#6B7280;white-space:nowrap">{{ $event['at']->format('d/m/Y H:i') }}</span>
        </div>
    @empty
        <p style="color:#6B7280">Aucun événement.</p>
    @endforelse
</div>
