<?php

namespace App\Services\Stock;

use App\Models\Company;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\PurchaseInvoiceItem;
use App\Models\StockBatch;
use App\Models\StockBatchMovement;
use App\Models\StockLoss;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lotes com validade (#97).
 *
 * O estoque total continua em products.quantity (quem dá entrada/baixa nele
 * são os fluxos de sempre). Este serviço só mantém o detalhe por lote:
 * entrada com validade, saída FEFO (o que vence primeiro sai primeiro) e
 * devolução ao lote certo quando uma venda é cancelada. Estoque sem lote
 * (anterior ao controle) nunca trava a venda: o que faltar nos lotes sai
 * do "sem lote".
 */
class StockBatchService
{
    public function receive(
        Product $product,
        float $quantity,
        ?Carbon $expiresAt = null,
        ?string $batchCode = null,
        ?float $unitCost = null,
        ?PurchaseInvoiceItem $invoiceItem = null,
    ): StockBatch {
        $quantity = round($quantity, 3);

        return StockBatch::create([
            'company_id' => $product->company_id,
            'product_id' => $product->id,
            'purchase_invoice_item_id' => $invoiceItem?->id,
            'batch_code' => $batchCode ? mb_substr(trim($batchCode), 0, 40) : null,
            'expires_at' => $expiresAt?->toDateString(),
            'quantity_initial' => $quantity,
            'quantity' => $quantity,
            'unit_cost' => $unitCost,
        ]);
    }

    /**
     * Baixa FEFO. Chamar dentro da transação da venda/perda.
     *
     * @return float quanto saiu de lotes (o resto saiu do estoque sem lote)
     */
    public function consume(Product $product, float $quantity, ?OrderItem $orderItem = null, ?StockLoss $loss = null, ?StockBatch $preferred = null): float
    {
        if (! $product->tracks_expiry) {
            return 0.0;
        }

        $left = round($quantity, 3);
        $taken = 0.0;

        $batches = StockBatch::where('company_id', $product->company_id)
            ->where('product_id', $product->id)
            ->available()
            ->fefo()
            ->lockForUpdate()
            ->get();

        // Perda de um lote específico (ex.: o vencido) sai dele primeiro.
        if ($preferred) {
            $batches = $batches->sortBy(fn (StockBatch $b) => $b->id === $preferred->id ? 0 : 1)->values();
        }

        foreach ($batches as $batch) {
            if ($left <= 0) {
                break;
            }

            $out = min($left, (float) $batch->quantity);
            $batch->update(['quantity' => round((float) $batch->quantity - $out, 3)]);

            StockBatchMovement::create([
                'company_id' => $product->company_id,
                'stock_batch_id' => $batch->id,
                'order_item_id' => $orderItem?->id,
                'stock_loss_id' => $loss?->id,
                'quantity' => $out,
            ]);

            $left = round($left - $out, 3);
            $taken = round($taken + $out, 3);
        }

        return $taken;
    }

    /** Devolve aos lotes o que uma venda tirou (cancelamento). */
    public function restoreOrderItem(OrderItem $item): void
    {
        $this->restore(StockBatchMovement::where('order_item_id', $item->id)->get());
    }

    /** Devolve aos lotes o que uma perda tirou (perda apagada). */
    public function restoreLoss(StockLoss $loss): void
    {
        $this->restore(StockBatchMovement::where('stock_loss_id', $loss->id)->get());
    }

    /**
     * Registra a perda de um lote vencido/estragado. A StockLoss já baixa o
     * estoque do produto; aqui o lote é baixado junto.
     */
    public function registerLoss(StockBatch $batch, ?float $quantity = null, string $reason = 'vencido', ?string $notes = null): StockLoss
    {
        return DB::transaction(function () use ($batch, $quantity, $reason, $notes) {
            $batch = StockBatch::whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $quantity = round(min($quantity ?? (float) $batch->quantity, (float) $batch->quantity), 3);

            return StockLoss::create([
                'company_id' => $batch->company_id,
                'product_id' => $batch->product_id,
                'stock_batch_id' => $batch->id,
                'quantity' => $quantity,
                'reason' => $reason,
                'notes' => $notes ?? $this->describe($batch),
            ]);
        });
    }

    /**
     * Lotes com saldo vencidos ou vencendo em até $days dias.
     *
     * @return Collection<int, StockBatch>
     */
    public function expiring(Company $company, int $days, int $limit = 200): Collection
    {
        return StockBatch::where('company_id', $company->id)
            ->available()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', today()->addDays($days)->toDateString())
            ->whereHas('product', fn ($q) => $q->where('tracks_expiry', true))
            ->with('product:id,name,unit_type,tracks_expiry')
            ->orderBy('expires_at')
            ->limit($limit)
            ->get();
    }

    /** Lote vencido com saldo do produto (o próximo a sair pelo FEFO), se houver. */
    public function expiredBatchOf(Product $product): ?StockBatch
    {
        if (! $product->tracks_expiry) {
            return null;
        }

        return StockBatch::where('company_id', $product->company_id)
            ->where('product_id', $product->id)
            ->available()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', today()->toDateString())
            ->orderBy('expires_at')
            ->first();
    }

    public function describe(StockBatch $batch): string
    {
        return trim(($batch->batch_code ? 'Lote '.$batch->batch_code.' · ' : '')
            .($batch->expires_at ? 'validade '.$batch->expires_at->format('d/m/Y') : 'sem validade'));
    }

    private function restore($movements): void
    {
        foreach ($movements as $movement) {
            StockBatch::whereKey($movement->stock_batch_id)->increment('quantity', (float) $movement->quantity);
            $movement->delete();
        }
    }
}
