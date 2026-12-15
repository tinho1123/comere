<?php

namespace App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages;

use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Services\Stock\PurchaseInvoiceService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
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
            Action::make('import_xml')
                ->label('Importar XML da nota')
                ->icon('heroicon-o-arrow-up-tray')
                ->modalHeading('Importar NF-e do fornecedor')
                ->modalDescription('Envie o arquivo .xml que o fornecedor manda junto com a nota (não o PDF do DANFE). Na próxima tela você confere os itens antes de dar entrada no estoque.')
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
