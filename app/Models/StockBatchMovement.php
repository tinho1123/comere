<?php

namespace App\Models;

use App\Casts\Quantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Saída de um lote (venda ou perda), para devolver ao lote certo. */
class StockBatchMovement extends Model
{
    protected $fillable = ['company_id', 'stock_batch_id', 'order_item_id', 'stock_loss_id', 'quantity'];

    protected $casts = ['quantity' => Quantity::class];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}
