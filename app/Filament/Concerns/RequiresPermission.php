<?php

namespace App\Filament\Concerns;

use App\Models\Company;
use App\Support\Permission;
use Filament\Facades\Filament;

/**
 * Tela do painel admin controlada pelo RBAC da loja: só aparece no menu e só
 * abre (inclusive pelo link) para o dono ou para quem tem a tela marcada no
 * perfil (Configurações › Perfis de acesso).
 *
 * Telas com regra própria (ex.: só lojas de varejo) põem essa regra em
 * canAccessScreen(); a permissão vale por cima dela.
 */
trait RequiresPermission
{
    public static function canAccess(array $parameters = []): bool
    {
        return static::screenAllowed() && static::canAccessScreen() && parent::canAccess();
    }

    /** Regra própria da tela, além da permissão. */
    public static function canAccessScreen(): bool
    {
        return true;
    }

    public static function screenPermission(): string
    {
        return Permission::screen(static::class);
    }

    public static function screenAllowed(): bool
    {
        $user = auth()->user();
        $tenant = Filament::getTenant();

        return $user !== null && $tenant instanceof Company && $user->canIn($tenant, static::screenPermission());
    }
}
