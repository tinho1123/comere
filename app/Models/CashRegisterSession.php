<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Turno de caixa do PDV: abre com um troco inicial, acumula as vendas e
 * fecha com a conferência do dinheiro contado x esperado.
 */
class CashRegisterSession extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'uuid',
        'company_id',
        'user_id',
        'status',
        'opening_amount',
        'supplies_amount',
        'withdrawals_amount',
        'expected_cash_amount',
        'counted_cash_amount',
        'difference_amount',
        'totals_by_payment_method',
        'sales_count',
        'closing_notes',
        'opened_at',
        'closed_at',
    ];

    protected $casts = [
        'opening_amount' => 'decimal:2',
        'supplies_amount' => 'decimal:2',
        'withdrawals_amount' => 'decimal:2',
        'expected_cash_amount' => 'decimal:2',
        'counted_cash_amount' => 'decimal:2',
        'difference_amount' => 'decimal:2',
        'totals_by_payment_method' => 'array',
        'sales_count' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (CashRegisterSession $session) {
            $session->uuid ??= (string) Str::uuid();
            $session->opened_at ??= now();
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN;
    }

    public function scopeOpen($query)
    {
        return $query->where('status', self::STATUS_OPEN);
    }
}
