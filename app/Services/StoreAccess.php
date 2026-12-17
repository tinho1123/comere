<?php

namespace App\Services;

use App\Models\Company;
use App\Models\StoreRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Regras de quem muda o acesso de quem na loja (tela Funcionários).
 *
 * - Só um dono marca ou desmarca alguém como dono, ou mexe no acesso de um dono.
 * - A loja nunca fica sem dono.
 * - Ninguém muda o próprio acesso nem se remove (pede a outra pessoa).
 */
class StoreAccess
{
    public function grant(Company $company, User $actor, User $target, bool $owner, ?int $roleId): void
    {
        if ($owner && ! $actor->isOwnerOf($company)) {
            throw ValidationException::withMessages(['is_owner' => 'Só um dono pode cadastrar outro dono.']);
        }

        $roleId = $this->validRole($company, $owner, $roleId);

        if ($target->companies()->whereKey($company->id)->exists()) {
            $this->change($company, $actor, $target, $owner, $roleId);

            return;
        }

        $company->users()->attach($target->id, ['is_owner' => $owner, 'store_role_id' => $owner ? null : $roleId]);
        $target->forgetPermissions();
    }

    public function change(Company $company, User $actor, User $target, bool $owner, ?int $roleId): void
    {
        if ($actor->is($target)) {
            throw ValidationException::withMessages(['store_role_id' => 'Você não pode mudar o seu próprio acesso. Peça a outro dono.']);
        }

        $targetIsOwner = $target->isOwnerOf($company);

        if (($owner || $targetIsOwner) && ! $actor->isOwnerOf($company)) {
            throw ValidationException::withMessages(['is_owner' => 'Só um dono pode mexer no acesso de um dono.']);
        }

        if ($targetIsOwner && ! $owner) {
            $this->keepAnOwner($company, $target);
        }

        $roleId = $this->validRole($company, $owner, $roleId);

        DB::table('companies_users')->where('company_id', $company->id)->where('user_id', $target->id)
            ->update(['is_owner' => $owner, 'store_role_id' => $owner ? null : $roleId, 'updated_at' => now()]);
        $target->forgetPermissions();
    }

    public function remove(Company $company, User $actor, User $target): void
    {
        if ($actor->is($target)) {
            throw ValidationException::withMessages(['user' => 'Você não pode se remover da loja. Peça a outro dono.']);
        }

        if ($target->isOwnerOf($company)) {
            if (! $actor->isOwnerOf($company)) {
                throw ValidationException::withMessages(['user' => 'Só um dono pode remover outro dono.']);
            }

            $this->keepAnOwner($company, $target);
        }

        $company->users()->detach($target->id);
        $target->forgetPermissions();
    }

    private function validRole(Company $company, bool $owner, ?int $roleId): ?int
    {
        if ($owner) {
            return null;
        }

        if (! $roleId || ! StoreRole::where('company_id', $company->id)->whereKey($roleId)->exists()) {
            throw ValidationException::withMessages(['store_role_id' => 'Escolha o perfil de acesso (ou marque como dono).']);
        }

        return $roleId;
    }

    private function keepAnOwner(Company $company, User $leaving): void
    {
        $others = DB::table('companies_users')->where('company_id', $company->id)
            ->where('is_owner', true)->where('user_id', '!=', $leaving->id)->exists();

        if (! $others) {
            throw ValidationException::withMessages(['is_owner' => 'A loja precisa de pelo menos um dono.']);
        }
    }
}
