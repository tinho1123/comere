<?php

namespace App\Filament\Admin\Resources\CashRegisterSessionResource\Pages;

use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Resources\CashRegisterSessionResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListCashRegisterSessions extends ListRecords
{
    protected static string $resource = CashRegisterSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('pos')
                ->label('Abrir Frente de Caixa')
                ->icon('heroicon-o-calculator')
                ->url(fn () => PointOfSale::getUrl()),
        ];
    }
}
