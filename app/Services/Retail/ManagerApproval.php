<?php

namespace App\Services\Retail;

use App\Models\Company;
use App\Models\User;
use App\Support\Permission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Autorização no caixa (RBAC).
 *
 * Quem tem a permissão da ação (ex.: pos.cancel_sale) faz direto. Quem não
 * tem precisa que outro usuário da loja, cujo perfil tenha essa permissão,
 * digite a senha numérica dele no próprio caixa.
 *
 * O pedido de senha vem no campo "manager_pin": o caixa reconhece esse
 * campo, pede a senha e repete a ação.
 */
class ManagerApproval
{
    public const FIELD = 'manager_pin';

    /** Tentativas erradas por usuário do caixa antes de esperar um minuto. */
    private const MAX_ATTEMPTS = 5;

    /**
     * @return User|null quem autorizou, ou null quando quem age já tem a permissão
     */
    public function require(Company $company, User $actor, ?string $pin, string $permission, string $what): ?User
    {
        if ($actor->canIn($company, $permission)) {
            return null;
        }

        $pin = preg_replace('/\D/', '', (string) $pin);

        if ($pin === '') {
            throw ValidationException::withMessages([self::FIELD => "Para {$what}, chame quem pode autorizar para digitar a senha."]);
        }

        $key = "manager-pin:{$company->id}:{$actor->id}";

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([self::FIELD => 'Muitas tentativas erradas. Espere '.RateLimiter::availableIn($key).' segundos e tente de novo.']);
        }

        // Não exige senha única (isso revelaria a senha dos outros): entre os
        // donos dessa senha, vale quem tem a permissão.
        $holders = $this->usersWithPin($company, $pin);

        if ($holders->isEmpty()) {
            RateLimiter::hit($key, 60);

            throw ValidationException::withMessages([self::FIELD => 'Senha incorreta.']);
        }

        $authorizer = $holders->first(fn (User $user) => $user->canIn($company, $permission));

        if (! $authorizer) {
            throw ValidationException::withMessages([self::FIELD => "{$holders->first()->name} não tem permissão para {$what}."]);
        }

        RateLimiter::clear($key);

        return $authorizer;
    }

    public function setPin(Company $company, User $user, string $pin): void
    {
        $pin = preg_replace('/\D/', '', $pin);

        if (strlen($pin) < 4 || strlen($pin) > 8) {
            throw ValidationException::withMessages(['pin' => 'A senha do caixa tem de 4 a 8 números.']);
        }

        DB::table('companies_users')->where('company_id', $company->id)->where('user_id', $user->id)
            ->update(['pos_pin' => Hash::make($pin), 'updated_at' => now()]);
    }

    public function hasPin(Company $company, User $user): bool
    {
        return DB::table('companies_users')->where('company_id', $company->id)->where('user_id', $user->id)
            ->whereNotNull('pos_pin')->exists();
    }

    /** Alguém da loja, com senha, pode autorizar esta permissão? */
    public function canBeAuthorized(Company $company, string $permission): bool
    {
        return $this->pinHolders($company)->contains(fn (User $user) => $user->canIn($company, $permission));
    }

    /** Permissões do caixa que, sem tê-las, o usuário pede a alguém. */
    public static function authorizable(): array
    {
        return [Permission::POS_CANCEL_ITEM, Permission::POS_DISCOUNT, Permission::POS_CANCEL_SALE, Permission::POS_WITHDRAWAL];
    }

    private function usersWithPin(Company $company, string $pin)
    {
        $ids = DB::table('companies_users')->where('company_id', $company->id)->whereNotNull('pos_pin')->get(['user_id', 'pos_pin'])
            ->filter(fn ($row) => Hash::check($pin, $row->pos_pin))->pluck('user_id');

        return User::whereIn('id', $ids)->orderBy('id')->get();
    }

    private function pinHolders(Company $company)
    {
        $ids = DB::table('companies_users')->where('company_id', $company->id)->whereNotNull('pos_pin')->pluck('user_id');

        return User::whereIn('id', $ids)->get();
    }
}
