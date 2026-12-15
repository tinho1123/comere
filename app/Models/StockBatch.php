<?php

namespace App\Models;

use App\Casts\Quantity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Lote de um produto com validade. quantity = o que ainda resta dele.
 */
class StockBatch extends Model
{
    protected $fillable = [
        'uuid', 'company_id', 'product_id', 'purchase_invoice_item_id', 'batch_code', 'expires_at',
        'quantity_initial', 'quantity', 'unit_cost',
    ];

    protected $casts = [
        'expires_at' => 'date',
        'quantity_initial' => Quantity::class,
        'quantity' => Quantity::class,
        'unit_cost' => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::creating(function (StockBatch $batch) {
            $batch->uuid ??= (string) Str::uuid();
        });
    }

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

    public function purchaseInvoiceItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoiceItem::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockBatchMovement::class);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('quantity', '>', 0);
    }

    /** Ordem FEFO: primeiro o que vence antes; sem validade por último. */
    public function scopeFefo(Builder $query): Builder
    {
        return $query->orderByRaw('expires_at IS NULL')->orderBy('expires_at')->orderBy('id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lt(today());
    }

    /** Dias até vencer (negativo = vencido há N dias). */
    public function daysToExpire(): ?int
    {
        return $this->expires_at ? (int) today()->diffInDays($this->expires_at, false) : null;
    }
}
