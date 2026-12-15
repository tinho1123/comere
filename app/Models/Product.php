<?php

namespace App\Models;

use App\Casts\Quantity;
use App\Rules\Barcode;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory;

    protected static function booted()
    {
        static::creating(function ($product) {
            if (! $product->uuid) {
                $product->uuid = (string) Str::uuid();
            }
        });

        static::saving(function ($product) {
            $product->barcode = Barcode::normalize($product->barcode);
        });
    }

    public const UNIT = 'un';

    public const KG = 'kg';

    protected $fillable = [
        'name',
        'barcode',
        'unit_type',
        'scale_code',
        'tracks_expiry',
        'ncm',
        'cest',
        'cfop',
        'tax_code',
        'icms_rate',
        'origin',
        'description',
        'amount',
        'discounts',
        'total_amount',
        'cost',
        'quantity',
        'image',
        'isCool',
        'is_for_favored',
        'favored_price',
        'is_marketplace',
        'payment_surcharges',
        'category_id',
        'subcategory_id',
        'supplier_id',
        'purchase_unit_size',
        'min_stock',
        'active',
        'uuid',
    ];

    protected $casts = [
        'active' => 'boolean',
        'isCool' => 'boolean',
        'is_for_favored' => 'boolean',
        'is_marketplace' => 'boolean',
        'payment_surcharges' => 'array',
        'cost' => 'decimal:2',
        'purchase_unit_size' => 'integer',
        'min_stock' => 'integer',
        'quantity' => Quantity::class,
        'scale_code' => 'integer',
        'tracks_expiry' => 'boolean',
    ];

    /**
     * Admin-only replenishment/cost data must never reach the client
     * marketplace or API, which serialize raw Product models.
     */
    protected $hidden = ['cost', 'supplier_id', 'purchase_unit_size', 'min_stock'];

    /**
     * Busca por código de barras sempre dentro da empresa — o mesmo EAN
     * existe em vários mercados e nunca pode vazar entre tenants.
     */
    public static function findByBarcode(int $companyId, ?string $barcode): ?self
    {
        $barcode = Barcode::normalize($barcode);

        if ($barcode === null) {
            return null;
        }

        return static::where('company_id', $companyId)->where('barcode', $barcode)->first();
    }

    /**
     * Preço de venda no balcão: o valor final (já com o desconto do
     * cadastro) quando existir, senão o preço cheio.
     */
    public function salePrice(): float
    {
        $final = (float) $this->total_amount;

        return $final > 0 ? $final : (float) $this->amount;
    }

    public function hasCost(): bool
    {
        return $this->cost !== null && (float) $this->cost > 0;
    }

    public function batches(): HasMany
    {
        return $this->hasMany(StockBatch::class);
    }

    public function isWeighed(): bool
    {
        return $this->unit_type === self::KG;
    }

    public static function unitOptions(): array
    {
        return [self::UNIT => 'Unidade (UN)', self::KG => 'Quilo (KG) — vendido por peso'];
    }

    /** "3" para unidade, "0,532 kg" para peso. */
    public function formatQuantity(float|int|null $quantity = null): string
    {
        return self::quantityLabel($quantity ?? $this->quantity, $this->unit_type);
    }

    public static function quantityLabel(float|int|null $quantity, ?string $unitType): string
    {
        $quantity = (float) $quantity;

        if ($unitType === self::KG) {
            return number_format($quantity, 3, ',', '.').' kg';
        }

        return fmod($quantity, 1.0) === 0.0 ? (string) (int) $quantity : number_format($quantity, 3, ',', '.');
    }

    public function hasSufficientStock(float|int $quantity): bool
    {
        return round((float) $this->quantity, 3) >= round((float) $quantity, 3);
    }

    /**
     * Decrements stock atomically and never lets it go below zero, even
     * under a race between two simultaneous sales of the same product.
     */
    public static function decrementStockSafely(int $productId, float|int $quantity): void
    {
        $quantity = round((float) $quantity, 3);

        // CASE WHEN instead of GREATEST() — the latter doesn't exist on
        // SQLite, which the test suite runs against.
        static::whereKey($productId)->update([
            'quantity' => DB::raw("CASE WHEN quantity >= {$quantity} THEN quantity - {$quantity} ELSE 0 END"),
        ]);
    }

    public static function restoreStock(int $productId, float|int $quantity): void
    {
        static::whereKey($productId)->increment('quantity', round((float) $quantity, 3));
    }

    /**
     * Checks stock for a list of order items (as submitted by a checkout
     * form/request), summing quantities per product first — a request
     * with the same product split across two rows must be checked against
     * its combined quantity, not each row against the full stock on its
     * own. Scoping to $companyId also keeps the error message (product
     * name + exact stock) from leaking a product that belongs to another
     * tenant.
     */
    public static function findInsufficientStockMessage(array $items, ?int $companyId = null): ?string
    {
        $quantitiesByProduct = [];

        foreach ($items as $item) {
            $productId = $item['product_id'] ?? null;

            if (! $productId) {
                continue;
            }

            $quantitiesByProduct[$productId] = ($quantitiesByProduct[$productId] ?? 0) + (int) ($item['quantity'] ?? 0);
        }

        foreach ($quantitiesByProduct as $productId => $quantity) {
            $product = $companyId
                ? static::where('company_id', $companyId)->find($productId)
                : static::find($productId);

            if ($product && ! $product->hasSufficientStock($quantity)) {
                return "Estoque insuficiente para \"{$product->name}\". Disponível: {$product->quantity}.";
            }
        }

        return null;
    }

    public function getSurchargeFor(string $paymentMethod, float $itemTotal, float|int $quantity = 1): float
    {
        $surcharges = $this->payment_surcharges ?? [];
        $config = $surcharges[$paymentMethod] ?? null;

        if (! $config || empty($config['amount'])) {
            return 0.0;
        }

        if ($config['type'] === 'percent') {
            return round($itemTotal * ($config['amount'] / 100), 2);
        }

        return round((float) $config['amount'] * $quantity, 2);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function category()
    {
        return $this->belongsTo(ProductsCategories::class, 'category_id');
    }

    public function subcategory()
    {
        return $this->belongsTo(ProductSubcategory::class, 'subcategory_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
