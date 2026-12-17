<?php

namespace App\Models;

use App\Services\Stock\StockBatchService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    use HasFactory;

    const STATUS_PENDING = 'pending';

    const STATUS_PROCESSING = 'processing';

    const STATUS_SHIPPED = 'shipped';

    const STATUS_DELIVERED = 'delivered';

    const STATUS_CANCELLED = 'cancelled';

    const CHANNEL_ONLINE = 'online';

    const CHANNEL_PRESENTIAL = 'presential';

    const PAYMENT_CASH = 'cash';

    const PAYMENT_DEBIT = 'debit';

    const PAYMENT_CREDIT = 'credit';

    const PAYMENT_PIX = 'pix';

    public const CARD_PAYMENT_METHODS = [self::PAYMENT_DEBIT, self::PAYMENT_CREDIT];

    public static function paymentOptions(): array
    {
        return [
            self::PAYMENT_CASH => 'Dinheiro',
            self::PAYMENT_DEBIT => 'Cartão de Débito',
            self::PAYMENT_CREDIT => 'Cartão de Crédito',
            self::PAYMENT_PIX => 'Pix',
            'favored' => 'Fiado',
        ];
    }

    /**
     * Cash, pix and (legacy) favored need the driver to confirm receiving
     * payment with a code; card payments are settled on the machine itself.
     */
    public static function requiresDeliveryPaymentConfirmation(?string $paymentMethod): bool
    {
        return $paymentMethod !== null && ! in_array($paymentMethod, self::CARD_PAYMENT_METHODS, true);
    }

    protected $fillable = [
        'uuid',
        'company_id',
        'cash_register_session_id',
        'client_id',
        'coupon_id',
        'estimated_ready_at',
        'subtotal',
        'discount_amount',
        'fee_amount',
        'total_amount',
        'received_amount',
        'change_amount',
        'status',
        'channel',
        'payment_method',
        'notes',
        'confirmed_at',
        'shipped_at',
        'delivered_at',
        'cancelled_at',
        'cancellation_reason',
        'cancelled_by_user_id',
        'cancel_authorized_by_user_id',
        'discount_authorized_by_user_id',
        'delivery_zip',
        'delivery_street',
        'delivery_number',
        'delivery_complement',
        'delivery_neighborhood',
        'delivery_city',
        'delivery_state',
        'delivery_latitude',
        'delivery_longitude',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'fee_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'received_amount' => 'decimal:2',
        'change_amount' => 'decimal:2',
        'delivery_latitude' => 'float',
        'delivery_longitude' => 'float',
        'confirmed_at' => 'datetime',
        'shipped_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'estimated_ready_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the Company that owns this order.
     */
    public function fiscalDocument(): HasOne
    {
        return $this->hasOne(FiscalDocument::class)->latestOfMany();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    public function cashRegisterSession(): BelongsTo
    {
        return $this->belongsTo(CashRegisterSession::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the coupon applied to this order, if any.
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * Get the items for this order.
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Get the route key name.
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Scope: get processing orders.
     */
    public function scopeProcessing($query)
    {
        return $query->where('status', self::STATUS_PROCESSING);
    }

    /**
     * Scope: get shipped orders.
     */
    public function scopeShipped($query)
    {
        return $query->where('status', self::STATUS_SHIPPED);
    }

    /**
     * Scope: get delivered orders.
     */
    public function scopeDelivered($query)
    {
        return $query->where('status', self::STATUS_DELIVERED);
    }

    /**
     * Check if the order can be approved.
     */
    public function canBeApproved(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    /**
     * Check if the order can be shipped.
     */
    public function canBeShipped(): bool
    {
        return $this->status === self::STATUS_PROCESSING;
    }

    /**
     * Check if the order can be delivered.
     */
    public function canBeDelivered(): bool
    {
        return $this->status === self::STATUS_SHIPPED;
    }

    /**
     * Check if the order is stuck as shipped with a delivery that failed.
     */
    public function hasUnresolvedFailedDelivery(): bool
    {
        return $this->status === self::STATUS_SHIPPED
            && $this->delivery?->status === Delivery::STATUS_FAILED;
    }

    /**
     * Check if the order can be cancelled (still open, not yet finalized).
     */
    public function canBeCancelled(): bool
    {
        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_SHIPPED,
        ], true);
    }

    /**
     * Approve the order.
     */
    public function approve(): void
    {
        if ($this->canBeApproved()) {
            $this->status = self::STATUS_PROCESSING;
            $this->confirmed_at = now();
            $this->save();
        }
    }

    /**
     * Ship the order.
     */
    public function ship(): void
    {
        if ($this->canBeShipped()) {
            $this->status = self::STATUS_SHIPPED;
            $this->shipped_at = now();
            $this->save();

            foreach ($this->items()->with('product')->get() as $item) {
                if ($item->product) {
                    Product::decrementStockSafely($item->product_id, $item->quantity);
                    app(StockBatchService::class)->consume($item->product, (float) $item->quantity, $item);
                }
            }
        }
    }

    /**
     * Deliver the order.
     */
    public function deliver(): void
    {
        if ($this->canBeDelivered()) {
            $this->status = self::STATUS_DELIVERED;
            $this->delivered_at = now();
            $this->save();
        }
    }

    /**
     * Cancel the order.
     */
    public function cancel(): void
    {
        if (! $this->canBeCancelled()) {
            return;
        }

        // O estoque só foi debitado se o pedido já tinha sido despachado (ship()).
        if ($this->status === self::STATUS_SHIPPED) {
            foreach ($this->items()->with('product')->get() as $item) {
                if ($item->product) {
                    $item->product->increment('quantity', $item->quantity);
                }
            }
        }

        $this->status = self::STATUS_CANCELLED;
        $this->cancelled_at = now();
        $this->save();
    }

    /**
     * Recalculate total amount.
     */
    public function recalculateTotal(): self
    {
        $subtotal = $this->items()->sum('total_amount');
        $this->subtotal = $subtotal;
        $this->total_amount = $subtotal - $this->discount_amount + $this->fee_amount;
        $this->save();

        return $this;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function delivery(): HasOne
    {
        return $this->hasOne(Delivery::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(OrderMessage::class);
    }

    /**
     * Whether the chat between client and store should still accept new
     * messages (closed/cancelled orders keep their history read-only).
     */
    public function isChatOpen(): bool
    {
        return ! in_array($this->status, [self::STATUS_DELIVERED, self::STATUS_CANCELLED], true);
    }
}
