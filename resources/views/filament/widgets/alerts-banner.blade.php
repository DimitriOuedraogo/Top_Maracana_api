<x-filament-widgets::widget>
    <div wire:poll.60s>
        @if (empty($alerts))
            <x-filament::section>
                <div style="display:flex;align-items:center;gap:.5rem;color:var(--mrc-primary)">
                    <x-filament::icon icon="heroicon-o-check-circle" style="width:1.5rem;height:1.5rem" />
                    <span style="font-weight:600">Tout fonctionne : file d'attente, planificateur et SMS sans problème.</span>
                </div>
            </x-filament::section>
        @else
            <x-filament::section heading="Alertes" icon="heroicon-o-exclamation-triangle" icon-color="danger">
                <ul style="display:flex;flex-direction:column;gap:.5rem">
                    @foreach ($alerts as $alert)
                        @php
                            $color = ['danger' => 'rgb(220 38 38)', 'warning' => 'rgb(217 119 6)', 'info' => 'rgb(37 99 235)'][$alert['level']];
                            $icon = ['danger' => 'heroicon-o-x-circle', 'warning' => 'heroicon-o-exclamation-triangle', 'info' => 'heroicon-o-information-circle'][$alert['level']];
                        @endphp
                        <li style="display:flex;align-items:center;gap:.5rem">
                            <x-filament::icon :icon="$icon" style="width:1.25rem;height:1.25rem;color:{{ $color }}" />
                            @if ($alert['url'])
                                <a href="{{ $alert['url'] }}" style="color:{{ $color }};text-decoration:underline">{{ $alert['message'] }}</a>
                            @else
                                <span style="color:{{ $color }}">{{ $alert['message'] }}</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif
    </div>
</x-filament-widgets::widget>
