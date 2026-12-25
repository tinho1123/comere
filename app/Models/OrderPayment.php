<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderPayment extends Model
{
    use HasUuid;

    protected $fillable = ['uuid', 'company_id', 'order_id', 'method', 'amount', 'card_brand', 'nsu', 'authorization_code', 'pix_txid'];

    /** Bandeiras (código tBand da NF-e). */
    public const CARD_BRANDS = [
        'visa' => ['label' => 'Visa', 'tband' => '01'],
        'mastercard' => ['label' => 'Mastercard', 'tband' => '02'],
        'elo' => ['label' => 'Elo', 'tband' => '07'],
        'hipercard' => ['label' => 'Hipercard', 'tband' => '08'],
        'amex' => ['label' => 'Amex', 'tband' => '03'],
        'outra' => ['label' => 'Outra', 'tband' => '99'],
    ];

    public static function brandOptions(): array
    {
        return array_map(fn ($b) => $b['label'], self::CARD_BRANDS);
    }

    protected $casts = ['amount' => 'decimal:2'];

    /** Loja dona do pagamento. O Filament usa esta relação para filtrar pela loja aberta. */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
