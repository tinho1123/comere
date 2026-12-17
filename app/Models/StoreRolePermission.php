<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StoreRolePermission extends Model
{
    public $timestamps = false;

    protected $fillable = ['store_role_id', 'permission'];

    public function role(): BelongsTo
    {
        return $this->belongsTo(StoreRole::class, 'store_role_id');
    }
}
