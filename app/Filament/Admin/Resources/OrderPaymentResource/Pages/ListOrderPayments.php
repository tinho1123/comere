<?php

namespace App\Filament\Admin\Resources\OrderPaymentResource\Pages;

use App\Filament\Admin\Resources\OrderPaymentResource;
use Filament\Resources\Pages\ListRecords;

class ListOrderPayments extends ListRecords
{
    protected static string $resource = OrderPaymentResource::class;

    public function getSubheading(): ?string
    {
        return 'Compare com o extrato da maquininha e do banco: cada venda em cartão ou Pix, com bandeira, NSU e o identificador do Pix.';
    }
}
