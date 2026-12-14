<?php

namespace App\Filament\Admin\Resources\IncomingNfeResource\Pages;

use App\Filament\Admin\Resources\IncomingNfeResource;
use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Models\CompanyFiscalSetting;
use App\Services\Fiscal\IncomingNfeService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\HtmlString;

class ListIncomingNfes extends ListRecords
{
    protected static string $resource = IncomingNfeResource::class;

    public function getSubheading(): string|HtmlString|null
    {
        $settings = CompanyFiscalSetting::where('company_id', Filament::getTenant()->id)->first();

        if (! $settings?->canUseDfe()) {
            return new HtmlString('<span style="color:#f59e0b;font-weight:600">Para buscar as notas na SEFAZ, cadastre o certificado digital A1 em Configurações → Nota Fiscal (NFC-e).</span>');
        }

        return $settings->dfe_next_sync_at
            ? 'Notas emitidas para o CNPJ da loja. Próxima busca automática na SEFAZ: '.$settings->dfe_next_sync_at->format('d/m H:i').'.'
            : 'Notas emitidas para o CNPJ da loja, buscadas na SEFAZ de hora em hora.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync')
                ->label('Buscar notas na SEFAZ')
                ->icon('heroicon-o-arrow-path')
                ->action(function () {
                    $result = app(IncomingNfeService::class)->sync(Filament::getTenant());
                    Notification::make()->title($result['message'])->{$result['found'] ? 'success' : 'info'}()->send();
                }),
            Action::make('entries')
                ->label('Entrada de notas')
                ->color('gray')
                ->icon('heroicon-o-document-arrow-down')
                ->url(fn () => PurchaseInvoiceResource::getUrl()),
        ];
    }
}
