<?php

namespace App\Filament\Admin\Resources\StockBatchResource\Pages;

use App\Filament\Admin\Resources\ProductResource\RelationManagers\BatchesRelationManager;
use App\Filament\Admin\Resources\StockBatchResource;
use Filament\Resources\Pages\ListRecords;

class ListStockBatches extends ListRecords
{
    protected static string $resource = StockBatchResource::class;

    public function getSubheading(): ?string
    {
        return 'A venda baixa sempre do lote que vence primeiro. Aviso de vencimento: '.StockBatchResource::alertDays().' dias (ajuste em Configurações → Módulo Varejo).';
    }

    protected function getHeaderActions(): array
    {
        return [BatchesRelationManager::entryAction()];
    }
}
