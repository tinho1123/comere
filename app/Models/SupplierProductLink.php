<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierProductLink extends Model
{
    protected $fillable = ['company_id', 'supplier_id', 'product_id', 'supplier_code', 'units_per_package'];

    protected $casts = ['units_per_package' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
