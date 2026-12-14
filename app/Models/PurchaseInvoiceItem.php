<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PurchaseInvoiceItem extends Model
{
    public const ACTION_LINK = 'link';

    public const ACTION_CREATE = 'create';

    public const ACTION_IGNORE = 'ignore';

    protected $fillable = [
        'uuid', 'company_id', 'purchase_invoice_id', 'item_number', 'supplier_code', 'ean', 'ean_unit',
        'description', 'ncm', 'cfop', 'unit', 'quantity', 'unit_price', 'total_cost', 'action', 'product_id',
        'units_per_package', 'sale_price', 'match_source',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'total_cost' => 'decimal:2',
        'sale_price' => 'decimal:2',
        'units_per_package' => 'integer',
        'item_number' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (PurchaseInvoiceItem $item) {
            $item->uuid ??= (string) Str::uuid();
        });
    }

    public static function actionLabels(): array
    {
        return [
            self::ACTION_LINK => 'Vincular a um produto',
            self::ACTION_CREATE => 'Criar produto novo',
            self::ACTION_IGNORE => 'Não dar entrada',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Unidades que entram no estoque (quantidade da nota × unidades por embalagem). */
    public function stockUnits(): int
    {
        return (int) round((float) $this->quantity * max(1, (int) $this->units_per_package));
    }

    /** Custo de cada unidade de estoque, com impostos e despesas da nota rateados. */
    public function unitCost(): float
    {
        $units = $this->stockUnits();

        return $units > 0 ? round((float) $this->total_cost / $units, 4) : 0.0;
    }
}
