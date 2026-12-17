<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class FiscalDocument extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_AUTHORIZED = 'authorized';

    public const STATUS_CONTINGENCY = 'contingency';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'uuid', 'company_id', 'order_id', 'model', 'environment', 'series', 'number', 'access_key', 'status',
        'contingency', 'protocol', 'status_code', 'status_message', 'xml', 'qr_code_url', 'consult_url',
        'total_amount', 'attempts', 'alert_stage', 'issued_at', 'authorized_at', 'cancelled_at', 'cancel_protocol', 'cancel_reason', 'cancel_xml',
    ];

    protected $hidden = ['xml', 'cancel_xml'];

    protected $casts = [
        'contingency' => 'boolean',
        'environment' => 'integer',
        'series' => 'integer',
        'number' => 'integer',
        'attempts' => 'integer',
        'total_amount' => 'decimal:2',
        'issued_at' => 'datetime',
        'authorized_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (FiscalDocument $doc) {
            $doc->uuid ??= (string) Str::uuid();
        });
    }

    public static function statusLabels(): array
    {
        return [
            self::STATUS_PENDING => 'Na fila',
            self::STATUS_AUTHORIZED => 'Autorizada',
            self::STATUS_CONTINGENCY => 'Contingência (falta transmitir)',
            self::STATUS_REJECTED => 'Rejeitada',
            self::STATUS_CANCELLED => 'Cancelada',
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

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Vale como documento fiscal para o consumidor (autorizada ou emitida em contingência). */
    public function isValidForCustomer(): bool
    {
        return in_array($this->status, [self::STATUS_AUTHORIZED, self::STATUS_CONTINGENCY], true);
    }
}
