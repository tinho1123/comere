<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Vínculo usuário–loja (companies_users), com o perfil de acesso nesta loja.
 *
 * Quem é vinculado sem perfil vira Dono: é o caso de quem cria a loja (painel
 * master) e de todo vínculo feito antes do RBAC. A tela de usuários sempre
 * escolhe o perfil.
 */
class CompanyUser extends Pivot
{
    protected $table = 'companies_users';

    public $incrementing = true;

    protected static function booted(): void
    {
        static::creating(function (CompanyUser $pivot) {
            if ($pivot->store_role_id === null && $pivot->company_id) {
                $pivot->store_role_id = StoreRole::ownerOf(Company::findOrFail($pivot->company_id))->id;
            }
        });
    }
}
