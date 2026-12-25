<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DeliveryFeedback extends Model
{
    use HasFactory;
    use HasUuid;

    protected $table = 'delivery_feedbacks';

    const RATING_GOOD = 'good';

    const RATING_BAD = 'bad';

    protected $fillable = [
        'uuid',
        'company_id',
        'delivery_id',
        'driver_id',
        'rating',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }
}
