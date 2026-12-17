<?php

namespace App\Http\Middleware;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\PointOfSale;
use App\Support\Permission;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O painel abre no Dashboard. Quem não tem essa tela no perfil vai para a
 * primeira tela que pode abrir — o operador de caixa cai direto na Frente de
 * Caixa — em vez de dar de cara com um erro 403.
 */
class RedirectToAllowedScreen
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('filament.admin.pages.dashboard') && ! Dashboard::canAccess()) {
            if (PointOfSale::canAccess()) {
                return new RedirectResponse(PointOfSale::getUrl());
            }

            foreach (Permission::screens() as $screen) {
                $class = $screen['class'];

                if ($class::canAccess() && method_exists($class, 'getUrl')) {
                    return new RedirectResponse($class::getUrl());
                }
            }

            abort(403, 'Seu perfil não tem acesso a nenhuma tela desta loja. Fale com o dono da loja.');
        }

        return $next($request);
    }
}
