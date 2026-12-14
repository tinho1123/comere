<?php

namespace App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages;

use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Models\IncomingNfe;
use App\Services\Fiscal\IncomingNfeService;
use App\Services\Stock\PurchaseInvoiceService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ListPurchaseInvoices extends ListRecords
{
    protected static string $resource = PurchaseInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('scan_danfe')
                ->label('Ler código de barras da nota')
                ->icon('heroicon-o-qr-code')
                ->modalHeading('Entrada pela nota em papel (DANFE)')
                ->modalDescription('Bipe o código de barras do DANFE (ou digite a chave de 44 números). O Comere busca a nota completa na SEFAZ com o certificado da loja.')
                ->modalSubmitActionLabel('Buscar nota')
                ->modalWidth('lg')
                ->schema([
                    TextInput::make('access_key')
                        ->label('Chave de acesso')
                        ->placeholder('0000 0000 0000 0000 0000 0000 0000 0000 0000 0000 0000')
                        ->autofocus()
                        ->required()
                        ->extraInputAttributes(['autocomplete' => 'off', 'inputmode' => 'numeric', 'style' => 'font-family: ui-monospace, monospace; letter-spacing: .05em']),
                ])
                ->action(function (array $data, Action $action) {
                    try {
                        $result = app(IncomingNfeService::class)->requestByKey(Filament::getTenant(), auth()->user(), $data['access_key']);
                    } catch (ValidationException $e) {
                        Notification::make()->title('Não foi possível buscar a nota')->body(collect($e->errors())->flatten()->first())->danger()->persistent()->send();
                        $action->halt();

                        return;
                    }

                    if ($invoice = $result['invoice']) {
                        Notification::make()->title("NF-e {$invoice->number} recebida da SEFAZ")->body('Confira os itens antes de dar entrada no estoque.')->success()->send();
                        $this->redirect(PurchaseInvoiceResource::getUrl('edit', ['record' => $invoice]));

                        return;
                    }

                    $incoming = $result['incoming'];
                    $notification = Notification::make()->body($result['message'])->persistent();

                    match ($incoming?->status) {
                        IncomingNfe::STATUS_PENDING => $notification->title('Nota pedida à SEFAZ')->info()
                            ->body($result['message'].' Acompanhe em "Notas a receber". Se tiver pressa, use "Enviar XML".'),
                        IncomingNfe::STATUS_CANCELLED => $notification->title('Nota cancelada pelo fornecedor')->warning(),
                        default => $notification->title('Nota indisponível na SEFAZ')->danger(),
                    };

                    $notification->send();
                }),
            Action::make('import_xml')
                ->label('Enviar XML')
                ->color('gray')
                ->icon('heroicon-o-arrow-up-tray')
                ->modalHeading('Importar NF-e do fornecedor')
                ->modalDescription('Alternativa ao código de barras: envie o arquivo .xml que o fornecedor manda junto com a nota (não o PDF do DANFE). Na próxima tela você confere os itens antes de dar entrada no estoque.')
                ->modalSubmitActionLabel('Importar')
                ->schema([
                    FileUpload::make('file')
                        ->label('Arquivo XML')
                        ->acceptedFileTypes(['text/xml', 'application/xml', '.xml'])
                        ->maxSize(2048)
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data, Action $action) {
                    /** @var TemporaryUploadedFile $file */
                    $file = $data['file'];

                    try {
                        $invoice = app(PurchaseInvoiceService::class)->import(
                            Filament::getTenant(),
                            auth()->user(),
                            (string) file_get_contents($file->getRealPath()),
                        );
                    } catch (ValidationException $e) {
                        Notification::make()->title('Não foi possível importar')->body(collect($e->errors())->flatten()->first())->danger()->persistent()->send();
                        $action->halt();

                        return;
                    }

                    $pending = $invoice->items->where('action', '!=', 'link')->count();
                    Notification::make()
                        ->title("NF-e {$invoice->number} importada")
                        ->body($pending ? "{$pending} item(ns) precisam de atenção (produto novo ou sem vínculo)." : 'Todos os itens foram vinculados aos produtos.')
                        ->success()
                        ->send();

                    $this->redirect(PurchaseInvoiceResource::getUrl('edit', ['record' => $invoice]));
                }),
        ];
    }
}
