<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\Login;
use App\Filament\Admin\Pages\OrdersKanbanPanel;
use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Pages\PosPin;
use App\Http\Middleware\RedirectToAllowedScreen;
use App\Http\Middleware\RemoveTenantScopes;
use App\Models\Company;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Facades\FilamentView;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            'panels::body.end',
            fn (): string => Blade::render('@include(\'filament.push-notification-init\')')
        );

        FilamentView::registerRenderHook(
            'panels::body.end',
            fn (): string => Blade::render('@include(\'filament.pending-orders-poll\')')
        );

        FilamentView::registerRenderHook(
            'panels::body.end',
            fn (): string => Blade::render('@include(\'filament.help-guide\')')
        );

        FilamentView::registerRenderHook(
            'panels::body.end',
            fn (): string => Blade::render('@include(\'filament.orders-kanban-shortcut\')')
        );

        // NFC-e parada, perto do prazo de 24 h da SEFAZ ou rejeitada: faixa no topo de toda tela.
        FilamentView::registerRenderHook(
            'panels::page.start',
            fn (): string => filament()->getTenant() && ! request()->routeIs(PointOfSale::getRouteName(), OrdersKanbanPanel::getRouteName())
                ? Blade::render('@include(\'filament.fiscal-alert-banner\')')
                : ''
        );
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->colors([
                'danger' => Color::Rose,
                'gray' => Color::Gray,
                'info' => Color::Blue,
                'primary' => Color::Indigo,
                'success' => Color::Emerald,
                'warning' => Color::Orange,
            ])
            ->tenant(
                model: Company::class,
                slugAttribute: 'uuid',
                ownershipRelationship: 'company'
            )
            ->userMenuItems([
                MenuItem::make()
                    ->label('Minha senha do caixa')
                    ->icon('heroicon-o-key')
                    ->url(fn (): string => PosPin::getUrl()),
            ])
            ->tenantMiddleware([
                RedirectToAllowedScreen::class,
            ])
            ->brandName('Painel do administrador')
            ->defaultThemeMode(ThemeMode::Dark)
            ->navigationGroups([
                NavigationGroup::make('Varejo')->collapsible(),
                NavigationGroup::make('Mesas')->collapsible(),
                NavigationGroup::make('Vendas')->collapsible(),
                NavigationGroup::make('Gestão')->collapsible()->collapsed(),
                NavigationGroup::make('Configurações')->collapsible()->collapsed(),
            ])
            ->sidebarCollapsibleOnDesktop()
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                RemoveTenantScopes::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
