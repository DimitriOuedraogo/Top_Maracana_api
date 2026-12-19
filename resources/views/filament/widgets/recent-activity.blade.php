<x-filament-widgets::widget>
    <x-filament::section heading="Activité récente" icon="heroicon-o-bolt">
        <div wire:poll.30s>
            @forelse ($events as $event)
                @php
                    $color = ['success' => 'var(--mrc-primary)', 'primary' => 'var(--mrc-primary)', 'info' => 'rgb(37 99 235)', 'gray' => 'rgb(107 114 128)', 'warning' => 'rgb(217 119 6)', 'danger' => 'rgb(220 38 38)'][$event['color']] ?? 'rgb(107 114 128)';
                @endphp
                <div style="display:flex;align-items:center;gap:.75rem;padding:.4rem 0;border-bottom:1px solid rgba(128,128,128,.15)">
                    <x-filament::icon :icon="$event['icon']" style="width:1.25rem;height:1.25rem;flex-shrink:0;color:{{ $color }}" />
                    <span style="flex:1">
                        @if ($event['url'])
                            <a href="{{ $event['url'] }}" style="text-decoration:underline">{{ $event['text'] }}</a>
                        @else
                            {{ $event['text'] }}
                        @endif
                    </span>
                    <span style="font-size:.8rem;opacity:.65;white-space:nowrap" title="{{ $event['at']->format('d/m/Y H:i') }}">{{ $event['at']->locale('fr')->diffForHumans() }}</span>
                </div>
            @empty
                <p style="opacity:.65">Aucune activité pour l'instant.</p>
            @endforelse
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
