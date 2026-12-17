<?php

namespace App\Models;

use App\Support\Permission;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements FilamentUser, HasTenants
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'uuid',
        'is_master',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $casts = [
        'password' => 'hashed',
        'is_master' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $model) {
            if (is_null($model->uuid)) {
                $model->uuid = Str::uuid();
            }
        });
    }

    public function isMaster(): bool
    {
        return (bool) $this->is_master;
    }

    public function company(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'companies_users')
            ->using(CompanyUser::class)
            ->withPivot('is_owner', 'store_role_id');
    }

    /** @var array<int, array<int, string>> permissões por loja, para não consultar a cada tela */
    private array $permissionCache = [];

    private function membership(Company $company): ?object
    {
        return DB::table('companies_users')->where('company_id', $company->id)->where('user_id', $this->id)->first(['is_owner', 'store_role_id']);
    }

    /** Dono da loja: acesso a tudo (o master também). */
    public function isOwnerOf(Company $company): bool
    {
        return $this->isMaster() || (bool) $this->membership($company)?->is_owner;
    }

    /** Perfil de acesso nesta loja (RBAC). Dono não precisa de perfil. */
    public function storeRoleIn(Company $company): ?StoreRole
    {
        $roleId = $this->membership($company)?->store_role_id;

        return $roleId ? StoreRole::where('company_id', $company->id)->find($roleId) : null;
    }

    /** @return array<int, string> */
    public function permissionsIn(Company $company): array
    {
        return $this->permissionCache[$company->id] ??= $this->isOwnerOf($company)
            ? array_keys(Permission::all())
            : ($this->storeRoleIn($company)?->permissionKeys() ?? []);
    }

    public function canIn(Company $company, string $permission): bool
    {
        return in_array($permission, $this->permissionsIn($company), true);
    }

    /** Pode abrir esta tela do painel (Resource/Page) nesta loja? */
    public function canAccessScreen(Company $company, string $screenClass): bool
    {
        return $this->canAccessTenant($company) && $this->canIn($company, Permission::screen($screenClass));
    }

    /** Tem alguma tela do painel além do caixa? */
    public function hasPanelAccessIn(Company $company): bool
    {
        return array_intersect($this->permissionsIn($company), Permission::panel()) !== [];
    }

    public function forgetPermissions(): void
    {
        $this->permissionCache = [];
    }

    public function companies(): BelongsToMany
    {
        return $this->company();
    }

    public function getTenants(Panel $panel): Collection
    {
        if ($this->isMaster()) {
            return Company::all();
        }

        return $this->companies()->get();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        if ($this->isMaster()) {
            return true;
        }

        return $this->companies()->wherePivot('company_id', $tenant->id)->exists();
    }

    public function canAccessPanel(Panel $panel): bool
    {
        if ($panel->getId() === 'master') {
            return $this->isMaster();
        }

        return true;
    }
}
