<x-filament-panels::page>
    <form wire:submit="save">
        {{ $this->form }}

        <div class="mt-6 flex gap-3 items-center">
            <x-filament::button type="submit" icon="heroicon-o-check">
                Salvar configurações
            </x-filament::button>

            @if (\Filament\Facades\Filament::getTenant()->isRetail())
                <x-filament::button tag="a" color="gray" icon="heroicon-o-calculator"
                    :href="\App\Filament\Admin\Pages\PointOfSale::getUrl()">
                    Abrir Frente de Caixa
                </x-filament::button>
            @endif
        </div>
    </form>
</x-filament-panels::page>
