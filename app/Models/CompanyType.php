<?php

namespace App\Models;

use App\Models\Concerns\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CompanyType extends Model
{
    use HasFactory;
    use HasUuid;

    protected $fillable = ['uuid', 'name', 'icon'];

    public function companies(): HasMany
    {
        return $this->hasMany(Company::class);
    }
}
