<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * NF-e de compra emitida contra o CNPJ da loja, obtida na SEFAZ.
 */
class IncomingNfe extends Model
{
    /** Só o resumo (achada na sincronização); o XML ainda não foi pedido. */
    public const STATUS_SUMMARY = 'summary';

    /** Ciência registrada; aguardando a SEFAZ liberar o XML completo. */
    public const STATUS_PENDING = 'pending';

    /** XML completo recebido, ainda não importado. */
    public const STATUS_AVAILABLE = 'available';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_CANCELLED = 'cancelled';

    public const SOURCE_BARCODE = 'barcode';

    public const SOURCE_SYNC = 'sync';

    protected $table = 'incoming_nfes';

    protected $fillable = [
        'uuid', 'company_id', 'user_id', 'access_key', 'nsu', 'source', 'status', 'issuer_document', 'issuer_name',
        'number', 'series', 'issued_at', 'total_amount', 'xml', 'manifested_at', 'attempts', 'next_attempt_at',
        'message', 'purchase_invoice_id',
    ];

    protected $hidden = ['xml'];

    protected $casts = [
        'nsu' => 'integer',
        'number' => 'integer',
        'series' => 'integer',
        'issued_at' => 'datetime',
        'total_amount' => 'decimal:2',
        'manifested_at' => 'datetime',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (IncomingNfe $nfe) {
            $nfe->uuid ??= (string) Str::uuid();
        });
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_SUMMARY => 'Nova',
            self::STATUS_PENDING => 'Aguardando SEFAZ',
            self::STATUS_AVAILABLE => 'Pronta para conferir',
            self::STATUS_IMPORTED => 'Importada',
            self::STATUS_UNAVAILABLE => 'Indisponível',
            self::STATUS_CANCELLED => 'Cancelada pelo fornecedor',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function purchaseInvoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class);
    }

    public function canImport(): bool
    {
        return in_array($this->status, [self::STATUS_SUMMARY, self::STATUS_PENDING, self::STATUS_AVAILABLE], true);
    }
}
