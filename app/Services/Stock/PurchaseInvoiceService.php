<?php

namespace App\Services\Stock;

use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\SupplierProductLink;
use App\Models\User;
use App\Rules\Barcode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Entrada de mercadoria pela NF-e do fornecedor.
 *
 * 1. import(): lê o XML, acha (ou cria) o fornecedor pelo CNPJ e deixa a nota
 *    como rascunho, com cada item já vinculado quando possível.
 * 2. Na tela de conferência o operador ajusta vínculos, unidades por caixa e
 *    preço dos produtos novos.
 * 3. confirm(): dá entrada no estoque, atualiza o custo e lembra os vínculos.
 */
class PurchaseInvoiceService
{
    public function __construct(
        private NfeXmlParser $parser,
        private StockBatchService $batches,
    ) {}

    public function import(Company $company, User $user, string $xml): PurchaseInvoice
    {
        $data = $this->parser->parse($xml);

        $existing = PurchaseInvoice::where('company_id', $company->id)->where('access_key', $data['access_key'])->first();

        if ($existing?->isConfirmed()) {
            throw ValidationException::withMessages([
                'xml' => "A nota {$existing->number} já deu entrada no estoque em {$existing->confirmed_at->format('d/m/Y H:i')}.",
            ]);
        }

        if ($existing) {
            return $existing; // rascunho já importado: continua a conferência
        }

        return DB::transaction(function () use ($company, $user, $xml, $data) {
            $supplier = $this->supplierFor($company, $data['issuer_document'], $data['issuer_name']);
            $path = "nfe-entrada/{$company->id}/{$data['access_key']}.xml";
            Storage::disk('local')->put($path, $xml);

            $invoice = PurchaseInvoice::create([
                'company_id' => $company->id,
                'supplier_id' => $supplier?->id,
                'user_id' => $user->id,
                'access_key' => $data['access_key'],
                'number' => $data['number'],
                'series' => $data['series'],
                'issued_at' => $data['issued_at'] ? Carbon::parse($data['issued_at'])->setTimezone(config('app.timezone')) : null,
                'issuer_document' => $data['issuer_document'],
                'issuer_name' => mb_substr($data['issuer_name'], 0, 255),
                'products_amount' => $data['products_amount'],
                'total_amount' => $data['total_amount'],
                'status' => PurchaseInvoice::STATUS_DRAFT,
                'xml_path' => $path,
            ]);

            foreach ($data['items'] as $item) {
                [$product, $factor, $source] = $this->match($company, $supplier, $item);

                PurchaseInvoiceItem::create([
                    'company_id' => $company->id,
                    'purchase_invoice_id' => $invoice->id,
                    'item_number' => $item['item_number'],
                    'supplier_code' => $item['supplier_code'] ? mb_substr($item['supplier_code'], 0, 60) : null,
                    'ean' => $item['ean'] ? substr($item['ean'], 0, 14) : null,
                    'ean_unit' => $item['ean_unit'] ? substr($item['ean_unit'], 0, 14) : null,
                    'description' => $item['description'] ?: 'Item '.$item['item_number'],
                    'ncm' => $item['ncm'] ? substr($item['ncm'], 0, 8) : null,
                    'cfop' => $item['cfop'] ? substr($item['cfop'], 0, 4) : null,
                    'unit' => $item['unit'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'total_cost' => $item['total_cost'],
                    'action' => $product ? PurchaseInvoiceItem::ACTION_LINK : PurchaseInvoiceItem::ACTION_CREATE,
                    'product_id' => $product?->id,
                    'units_per_package' => $factor,
                    'match_source' => $source,
                    'batch_code' => $item['batch_code'] ?? null,
                    'expires_at' => $item['expires_at'] ?? null,
                ]);
            }

            return $invoice->load('items');
        });
    }

    /**
     * Ordem de busca: vínculo já usado com este fornecedor → EAN da unidade
     * (cEANTrib) → EAN da embalagem (cEAN).
     *
     * @return array{0: Product|null, 1: int, 2: string|null}
     */
    private function match(Company $company, ?Supplier $supplier, array $item): array
    {
        $guessedFactor = $this->guessFactor($item);

        if ($supplier && $item['supplier_code']) {
            $link = SupplierProductLink::where('company_id', $company->id)
                ->where('supplier_id', $supplier->id)
                ->where('supplier_code', $item['supplier_code'])
                ->with('product')
                ->first();

            if ($link?->product) {
                return [$link->product, max(1, $link->units_per_package), 'memory'];
            }
        }

        if ($item['ean_unit'] && $item['ean_unit'] !== $item['ean'] && $product = Product::findByBarcode($company->id, $item['ean_unit'])) {
            return [$product, $guessedFactor, 'ean_unit'];
        }

        if ($item['ean'] && $product = Product::findByBarcode($company->id, $item['ean'])) {
            return [$product, 1, 'ean'];
        }

        if ($item['ean_unit'] && $product = Product::findByBarcode($company->id, $item['ean_unit'])) {
            return [$product, $guessedFactor, 'ean_unit'];
        }

        return [null, $guessedFactor, null];
    }

    /**
     * Quando a nota vende "1 CX" mas a unidade tributável é "12 UN", a
     * própria NF-e diz quantas unidades vêm por caixa (qTrib ÷ qCom).
     */
    private function guessFactor(array $item): int
    {
        $quantity = (float) $item['quantity'];
        $taxQuantity = (float) ($item['tax_quantity'] ?? 0);

        if ($quantity > 0 && $taxQuantity > $quantity) {
            $factor = $taxQuantity / $quantity;

            if (abs($factor - round($factor)) < 0.001) {
                return (int) round($factor);
            }
        }

        return 1;
    }

    private function supplierFor(Company $company, string $document, string $name): ?Supplier
    {
        $document = preg_replace('/\D/', '', $document);

        if ($document === '') {
            return null;
        }

        return Supplier::firstOrCreate(
            ['company_id' => $company->id, 'document_number' => $document],
            ['uuid' => (string) Str::uuid(), 'name' => mb_substr($name, 0, 255)],
        );
    }

    /**
     * Dá entrada no estoque. Tudo ou nada: se um item tiver problema, nada
     * é gravado e a mensagem diz qual item corrigir.
     */
    public function confirm(PurchaseInvoice $invoice, string $costMethod = PurchaseInvoice::COST_LAST, ?int $categoryId = null): PurchaseInvoice
    {
        if (! in_array($costMethod, [PurchaseInvoice::COST_LAST, PurchaseInvoice::COST_AVERAGE], true)) {
            $costMethod = PurchaseInvoice::COST_LAST;
        }

        return DB::transaction(function () use ($invoice, $costMethod, $categoryId) {
            $invoice = PurchaseInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->isConfirmed()) {
                throw ValidationException::withMessages(['invoice' => 'Esta nota já deu entrada no estoque.']);
            }

            $items = $invoice->items()->get();
            $this->validateItems($invoice, $items, $categoryId);

            foreach ($items as $item) {
                if ($item->action === PurchaseInvoiceItem::ACTION_IGNORE) {
                    continue;
                }

                $units = $item->stockUnits();
                $unitCost = $item->unitCost();

                $product = $item->action === PurchaseInvoiceItem::ACTION_CREATE
                    ? $this->createProduct($invoice, $item, $categoryId)
                    : Product::where('company_id', $invoice->company_id)->lockForUpdate()->findOrFail($item->product_id);

                $currentQty = max(0.0, (float) $product->quantity);
                $currentCost = $product->cost !== null ? (float) $product->cost : null;

                $newCost = ($costMethod === PurchaseInvoice::COST_AVERAGE && $currentCost !== null && $currentQty > 0)
                    ? ($currentQty * $currentCost + $units * $unitCost) / ($currentQty + $units)
                    : $unitCost;

                $product->forceFill([
                    'cost' => round($newCost, 2),
                    'supplier_id' => $product->supplier_id ?? $invoice->supplier_id,
                    'purchase_unit_size' => max(1, $item->units_per_package),
                ])->save();
                Product::restoreStock($product->id, $units);

                // Produto com validade (ou nota com lote/validade): vira um lote.
                if ($item->expires_at || $item->batch_code) {
                    $product->forceFill(['tracks_expiry' => true])->save();
                }

                if ($product->tracks_expiry) {
                    $this->batches->receive($product, (float) $units, $item->expires_at, $item->batch_code, $unitCost, $item);
                }

                $item->update(['product_id' => $product->id]);

                if ($invoice->supplier_id && $item->supplier_code) {
                    SupplierProductLink::updateOrCreate(
                        ['supplier_id' => $invoice->supplier_id, 'supplier_code' => $item->supplier_code],
                        ['company_id' => $invoice->company_id, 'product_id' => $product->id, 'units_per_package' => max(1, $item->units_per_package)],
                    );
                }

                // Pedido ao fornecedor que estava em aberto para este produto
                // foi entregue por esta nota. Não usa markReceived(): o
                // estoque já entrou acima.
                if ($invoice->supplier_id) {
                    SupplierOrder::where('company_id', $invoice->company_id)
                        ->where('supplier_id', $invoice->supplier_id)
                        ->where('product_id', $product->id)
                        ->where('status', SupplierOrder::STATUS_PENDING)
                        ->update(['status' => SupplierOrder::STATUS_RECEIVED, 'received_at' => now()]);
                }
            }

            $invoice->update([
                'status' => PurchaseInvoice::STATUS_CONFIRMED,
                'cost_method' => $costMethod,
                'confirmed_at' => now(),
            ]);

            return $invoice->refresh();
        });
    }

    private function validateItems(PurchaseInvoice $invoice, $items, ?int $categoryId): void
    {
        $errors = [];

        foreach ($items as $item) {
            $label = "Item {$item->item_number} ({$item->description})";

            if ($item->action === PurchaseInvoiceItem::ACTION_IGNORE) {
                continue;
            }

            if ($item->units_per_package < 1) {
                $errors[] = "{$label}: unidades por embalagem deve ser 1 ou mais.";
            }

            if ($item->stockUnits() <= 0) {
                $errors[] = "{$label}: a quantidade que entra no estoque ficou zero.";
            }

            if ($item->action === PurchaseInvoiceItem::ACTION_LINK) {
                $exists = $item->product_id && Product::where('company_id', $invoice->company_id)->whereKey($item->product_id)->exists();

                if (! $exists) {
                    $errors[] = "{$label}: escolha o produto a vincular.";
                }
            }

            if ($item->action === PurchaseInvoiceItem::ACTION_CREATE) {
                if ((float) $item->sale_price <= 0) {
                    $errors[] = "{$label}: informe o preço de venda do produto novo.";
                }

                if (! $categoryId) {
                    $errors[] = 'Escolha a categoria dos produtos novos.';
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages(['items' => array_values(array_unique($errors))]);
        }
    }

    private function createProduct(PurchaseInvoice $invoice, PurchaseInvoiceItem $item, int $categoryId): Product
    {
        // O EAN da unidade é o que o caixa vai bipar; o da caixa só serve
        // se o produto for vendido fechado.
        $barcode = null;
        foreach ([$item->ean_unit, $item->units_per_package === 1 ? $item->ean : null] as $candidate) {
            if ($candidate && Barcode::hasValidCheckDigit($candidate) && ! Product::findByBarcode($invoice->company_id, $candidate)) {
                $barcode = $candidate;
                break;
            }
        }

        $product = new Product([
            'uuid' => (string) Str::uuid(),
            'name' => mb_substr($item->description, 0, 255),
            'barcode' => $barcode,
            'description' => '',
            'amount' => (float) $item->sale_price,
            'discounts' => 0,
            'total_amount' => (float) $item->sale_price,
            'quantity' => 0,
            // Nota em KG (frios, carnes, hortifruti): produto vendido por peso.
            'unit_type' => strtoupper(trim((string) $item->unit)) === 'KG' ? Product::KG : Product::UNIT,
            'category_id' => $categoryId,
            'active' => true,
        ]);
        $product->company_id = $invoice->company_id;
        $product->save();

        return $product;
    }
}
