<?php

namespace App\Providers;

use App\Models\Company;
use App\Models\User;
use App\Support\Permission;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // RBAC da loja: $user->can('pos.cancel_sale') confere o perfil do
        // usuário na loja aberta no painel. Outras habilidades seguem o fluxo normal.
        Gate::before(function (User $user, string $ability) {
            if (! Permission::exists($ability)) {
                return null;
            }

            $tenant = Filament::getTenant();

            return $tenant instanceof Company && $user->canIn($tenant, $ability);
        });

        //
    }
}
