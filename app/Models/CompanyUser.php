<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Vínculo usuário–loja (companies_users): dono ou funcionário com um perfil.
 *
 * Vínculo feito sem dizer nada (painel master criando a loja e o primeiro
 * usuário, vínculos antigos) é de dono. A tela de Funcionários sempre diz
 * se é dono ou qual o perfil.
 */
class CompanyUser extends Pivot
{
    protected $table = 'companies_users';

    public $incrementing = true;

    protected $casts = ['is_owner' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (CompanyUser $pivot) {
            if (! array_key_exists('is_owner', $pivot->getAttributes())) {
                $pivot->is_owner = $pivot->store_role_id === null;
            }
        });
    }
}
