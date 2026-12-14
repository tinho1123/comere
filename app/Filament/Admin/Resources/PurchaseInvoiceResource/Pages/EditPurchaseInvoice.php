<?php

namespace App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages;

use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Models\PurchaseInvoice;
use App\Services\Stock\PurchaseInvoiceService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

class EditPurchaseInvoice extends EditRecord
{
    protected static string $resource = PurchaseInvoiceResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->isConfirmed() ? 'Nota de entrada' : 'Conferir nota de entrada';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('confirm')
                ->label('Dar entrada no estoque')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(fn () => ! $this->getRecord()->isConfirmed())
                ->requiresConfirmation()
                ->modalHeading('Dar entrada no estoque?')
                ->modalDescription('As quantidades serão somadas ao estoque, o custo dos produtos será atualizado e os produtos novos serão criados. Depois disso a nota não pode mais ser alterada.')
                ->modalSubmitActionLabel('Dar entrada')
                ->action(function (Actions\Action $action) {
                    $this->save(shouldRedirect: false, shouldSendSavedNotification: false);

                    try {
                        $invoice = app(PurchaseInvoiceService::class)->confirm(
                            $this->getRecord(),
                            $this->getRecord()->cost_method,
                            ($this->data['new_products_category_id'] ?? null) ? (int) $this->data['new_products_category_id'] : null,
                        );
                    } catch (ValidationException $e) {
                        Notification::make()->title('Confira os itens')
                            ->body(implode("\n", collect($e->errors())->flatten()->all()))
                            ->danger()->persistent()->send();
                        $action->halt();

                        return;
                    }

                    $units = $invoice->items->where('action', '!=', 'ignore')->sum(fn ($item) => $item->stockUnits());
                    Notification::make()->title('Entrada feita')->body("{$units} unidades somadas ao estoque.")->success()->send();
                    $this->redirect(PurchaseInvoiceResource::getUrl('index'));
                }),
            Actions\DeleteAction::make()
                ->label('Descartar rascunho')
                ->visible(fn () => ! $this->getRecord()->isConfirmed()),
        ];
    }

    protected function getFormActions(): array
    {
        if ($this->getRecord()->isConfirmed()) {
            return [];
        }

        return [$this->getSaveFormAction()->label('Salvar conferência'), $this->getCancelFormAction()];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        abort_if($this->getRecord()->isConfirmed(), 403);

        return ['cost_method' => in_array($data['cost_method'] ?? null, [PurchaseInvoice::COST_LAST, PurchaseInvoice::COST_AVERAGE], true)
            ? $data['cost_method'] : PurchaseInvoice::COST_LAST];
    }
}
