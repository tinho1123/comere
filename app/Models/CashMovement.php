<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CashMovement extends Model
{
    public const TYPE_WITHDRAWAL = 'sangria';

    public const TYPE_SUPPLY = 'suprimento';

    protected $fillable = ['uuid', 'company_id', 'cash_register_session_id', 'user_id', 'authorized_by_user_id', 'type', 'amount', 'reason'];

    protected $casts = ['amount' => 'decimal:2'];

    protected static function booted(): void
    {
        static::creating(function (CashMovement $movement) {
            $movement->uuid ??= (string) Str::uuid();
        });
    }

    public static function typeLabels(): array
    {
        return [self::TYPE_WITHDRAWAL => 'Sangria', self::TYPE_SUPPLY => 'Suprimento'];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(CashRegisterSession::class, 'cash_register_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
