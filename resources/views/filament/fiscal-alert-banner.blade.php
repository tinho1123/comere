@php
    use App\Filament\Admin\Resources\FiscalDocumentResource;
    use App\Services\Fiscal\FiscalAlerts;

    // Só para quem pode ver as notas fiscais desta loja.
    $alert = FiscalDocumentResource::canAccess() ? app(FiscalAlerts::class)->summary(filament()->getTenant()) : null;
    $danger = $alert && $alert['stage'] >= FiscalAlerts::NEAR_DEADLINE;
@endphp

@if ($alert)
    <div data-fiscal-alert="{{ $alert['stage'] }}" role="alert"
         style="margin-bottom:1rem; border-radius:.75rem; padding:.75rem 1rem; display:flex; gap:.75rem; align-items:flex-start;
                border:1px solid {{ $danger ? 'rgba(239,68,68,.45)' : 'rgba(245,158,11,.45)' }};
                background:{{ $danger ? 'rgba(239,68,68,.10)' : 'rgba(245,158,11,.10)' }};">
        <x-filament::icon icon="heroicon-o-exclamation-triangle"
            style="width:1.4rem; height:1.4rem; flex:none; color:{{ $danger ? 'rgb(239,68,68)' : 'rgb(217,119,6)' }}" />
        <div style="flex:1; min-width:0">
            <div style="font-weight:600">{{ $alert['title'] }}</div>
            <div style="font-size:.875rem; opacity:.8">{{ $alert['detail'] }}</div>
        </div>
        <x-filament::link :href="FiscalDocumentResource::getUrl('index')" icon="heroicon-m-arrow-right" icon-position="after" size="sm">
            Ver notas
        </x-filament::link>
    </div>
@endif
