<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Nota fiscal de compra (NF-e do fornecedor) importada pelo XML.
 * Fica como rascunho até a conferência; ao confirmar, dá entrada no estoque.
 */
class PurchaseInvoice extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    public const COST_LAST = 'last';

    public const COST_AVERAGE = 'average';

    protected $fillable = [
        'uuid', 'company_id', 'supplier_id', 'user_id', 'access_key', 'number', 'series', 'issued_at',
        'issuer_document', 'issuer_name', 'products_amount', 'total_amount', 'status', 'cost_method',
        'confirmed_at', 'xml_path',
    ];

    protected $casts = [
        'issued_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'products_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
    ];

    protected static function booted(): void
    {
        static::creating(function (PurchaseInvoice $invoice) {
            $invoice->uuid ??= (string) Str::uuid();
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

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseInvoiceItem::class)->orderBy('item_number');
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    public static function formatDocument(?string $cnpj): string
    {
        $d = preg_replace('/\D/', '', (string) $cnpj);

        return strlen($d) === 14
            ? substr($d, 0, 2).'.'.substr($d, 2, 3).'.'.substr($d, 5, 3).'/'.substr($d, 8, 4).'-'.substr($d, 12, 2)
            : $d;
    }
}
