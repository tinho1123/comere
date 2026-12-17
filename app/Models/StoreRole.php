<?php

namespace App\Models;

use App\Support\Permission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Perfil de acesso de uma loja (RBAC). As permissões vêm do catálogo
 * App\Support\Permission; o perfil "Dono" (is_owner) tem todas, sempre.
 */
class StoreRole extends Model
{
    protected $fillable = ['uuid', 'company_id', 'key', 'name', 'description', 'is_owner'];

    protected $casts = ['is_owner' => 'boolean'];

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
        if ($this->is_owner) {
            return array_keys(Permission::all());
        }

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

    public static function ownerOf(Company $company): self
    {
        return self::ensureDefaultsFor($company)->firstWhere('is_owner', true);
    }

    /**
     * Cria os perfis padrão da loja que ainda não existem.
     *
     * @return Collection<int, StoreRole>
     */
    public static function ensureDefaultsFor(Company $company)
    {
        $roles = self::where('company_id', $company->id)->get();

        foreach (Permission::defaultRoles() as $key => $definition) {
            if ($roles->contains('key', $key)) {
                continue;
            }

            $role = self::create([
                'company_id' => $company->id,
                'key' => $key,
                // Se a loja já criou um perfil com esse nome, o padrão fica com outro.
                'name' => $roles->contains('name', $definition['name']) ? $definition['name'].' (padrão)' : $definition['name'],
                'description' => $definition['description'],
                'is_owner' => $definition['owner'],
            ]);
            $role->syncPermissions($definition['permissions']);
            $roles->push($role);
        }

        return $roles;
    }
}
