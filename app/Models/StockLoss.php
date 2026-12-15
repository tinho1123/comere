<?php

namespace App\Models;

use App\Casts\Quantity;
use App\Services\Stock\StockBatchService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class StockLoss extends Model
{
    use HasFactory;

    protected static function booted()
    {
        static::creating(function (StockLoss $loss) {
            if (! $loss->uuid) {
                $loss->uuid = (string) Str::uuid();
            }
        });

        static::created(function (StockLoss $loss) {
            $loss->product()->decrement('quantity', $loss->quantity);

            // Produto com validade: a perda sai do lote informado (ou do que vence primeiro).
            if ($loss->product?->tracks_expiry) {
                app(StockBatchService::class)->consume($loss->product, (float) $loss->quantity, loss: $loss, preferred: $loss->batch);
            }
        });

        // Deleting a loss record (e.g. registered by mistake) must give the
        // stock back, or the product ends up permanently short by the
        // mistaken amount.
        // Antes de apagar: os movimentos do lote somem junto (cascade).
        static::deleting(function (StockLoss $loss) {
            app(StockBatchService::class)->restoreLoss($loss);
        });

        static::deleted(function (StockLoss $loss) {
            $loss->product()->increment('quantity', $loss->quantity);
        });
    }

    protected $fillable = [
        'uuid',
        'company_id',
        'product_id',
        'stock_batch_id',
        'quantity',
        'reason',
        'notes',
    ];

    protected $casts = [
        'quantity' => Quantity::class,
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'stock_batch_id');
    }
}
