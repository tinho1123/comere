<?php

namespace App\Models;

use App\Support\Permission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Perfil de acesso criado pela loja (RBAC): o que os funcionários com este
 * perfil acessam — telas do painel e ações do caixa (App\Support\Permission).
 */
class StoreRole extends Model
{
    protected $fillable = ['uuid', 'company_id', 'name', 'description'];

    protected static function booted(): void
    {
        static::creating(function (StoreRole $role) {
            $role->uuid ??= (string) Str::uuid();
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

    public function permissionRows(): HasMany
    {
        return $this->hasMany(StoreRolePermission::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'companies_users', 'store_role_id', 'user_id');
    }

    /** @return array<int, string> */
    public function permissionKeys(): array
    {
        return $this->permissionRows()->pluck('permission')
            ->filter(fn ($p) => Permission::exists($p))->values()->all();
    }

    public function syncPermissions(array $permissions): void
    {
        $permissions = array_values(array_unique(array_filter($permissions, fn ($p) => Permission::exists($p))));

        DB::transaction(function () use ($permissions) {
            $this->permissionRows()->whereNotIn('permission', $permissions)->delete();
            $existing = $this->permissionRows()->pluck('permission')->all();

            foreach (array_diff($permissions, $existing) as $permission) {
                $this->permissionRows()->create(['permission' => $permission]);
            }
        });
    }
}
