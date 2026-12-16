<x-filament-panels::page>
    @php
        $summary = $this->summary();
        $badge = [
            'ok' => ['success', 'Pronto', 'heroicon-m-check-circle'],
            'todo' => ['danger', 'Pendente', 'heroicon-m-x-circle'],
            'warn' => ['warning', 'Atenção', 'heroicon-m-exclamation-triangle'],
        ];
    @endphp

    <x-filament::section>
        <div style="display:flex; align-items:center; gap:.75rem; flex-wrap:wrap">
            @if ($summary['todo'] === 0)
                <x-filament::badge color="success" icon="heroicon-m-check-circle" size="lg">Pronto para abrir</x-filament::badge>
                <span>Nada trava a venda no caixa.@if ($summary['warn']) Ainda há {{ $summary['warn'] }} {{ $summary['warn'] === 1 ? 'ponto' : 'pontos' }} de atenção abaixo.@endif</span>
            @else
                <x-filament::badge color="danger" icon="heroicon-m-x-circle" size="lg">
                    {{ $summary['todo'] }} {{ $summary['todo'] === 1 ? 'pendência' : 'pendências' }}
                </x-filament::badge>
                <span>Resolva antes de abrir: cada uma trava uma venda ou a nota fiscal.</span>
            @endif
        </div>
    </x-filament::section>

    @foreach ($this->sections() as $section => $items)
        <x-filament::section :heading="$section">
            <div style="display:flex; flex-direction:column; gap:1rem">
                @foreach ($items as $item)
                    @php([$color, $label, $icon] = $badge[$item['status']])
                    <div data-check="{{ $item['key'] }}" data-status="{{ $item['status'] }}"
                         style="display:flex; gap:.75rem; align-items:flex-start">
                        <div style="flex:0 0 6.5rem">
                            <x-filament::badge :color="$color" :icon="$icon">{{ $label }}</x-filament::badge>
                        </div>
                        <div style="flex:1; min-width:0">
                            <div style="font-weight:600">{{ $item['title'] }}</div>
                            <div style="opacity:.75; font-size:.875rem">{{ $item['detail'] }}</div>
                        </div>
                        @if ($item['url'] && $item['link'])
                            <x-filament::link :href="$item['url']" icon="heroicon-m-arrow-right" icon-position="after" size="sm">
                                {{ $item['link'] }}
                            </x-filament::link>
                        @endif
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endforeach
</x-filament-panels::page>
