<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Concerns\RequiresPermission;
use App\Services\Retail\OpeningChecklist as Checklist;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;

/**
 * Checklist de abertura do varejo: o que falta para o caixa vender (e
 * emitir a nota) no primeiro dia. A regra fica em Services\Retail\OpeningChecklist.
 */
class OpeningChecklist extends Page
{
    use RequiresPermission;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'Abertura da loja';

    protected static ?string $title = 'Pronto para abrir?';

    protected static ?string $slug = 'abertura-da-loja';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.admin.pages.opening-checklist';

    public static function getNavigationGroup(): ?string
    {
        return 'Varejo';
    }

    public static function canAccessScreen(): bool
    {
        return (bool) Filament::getTenant()?->isRetail();
    }

    /** Fica no menu só enquanto houver pendência que trava a venda. */
    public static function getNavigationBadge(): ?string
    {
        $company = Filament::getTenant();
        $todo = $company ? app(Checklist::class)->summary($company)['todo'] : 0;

        return $todo > 0 ? (string) $todo : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function sections(): array
    {
        return app(Checklist::class)->sections(Filament::getTenant());
    }

    public function summary(): array
    {
        return app(Checklist::class)->summary(Filament::getTenant());
    }
}
