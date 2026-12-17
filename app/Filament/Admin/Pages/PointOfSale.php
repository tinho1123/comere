<?php

namespace App\Filament\Admin\Pages;

use App\Support\Permission;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * Frente de Caixa (PDV) do módulo Varejo: tela cheia, operada por teclado
 * e leitor de código de barras. A lógica fica em PosController/PosSaleService;
 * esta página só entrega a tela.
 */
class PointOfSale extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?string $navigationLabel = 'Frente de Caixa';

    protected static ?string $title = 'Frente de Caixa';

    protected static ?string $slug = 'frente-de-caixa';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.admin.pages.point-of-sale';

    public static function getNavigationGroup(): ?string
    {
        return 'Varejo';
    }

    public static function canAccess(): bool
    {
        $tenant = Filament::getTenant();

        return (bool) $tenant?->isRetail() && (bool) auth()->user()?->canIn($tenant, Permission::POS_USE);
    }
}
