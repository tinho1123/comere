<?php

namespace App\Support;

use App\Filament\Admin\Pages\Login;
use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Pages\PosPin;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Throwable;

/**
 * Catálogo de permissões da loja (RBAC). Cada loja monta os próprios perfis
 * (store_roles) escolhendo daqui o que cada um acessa:
 *
 * - Ações do caixa: fixas, listadas abaixo.
 * - Telas do painel: lidas do próprio painel admin (cada Resource e Page).
 *   Uma tela nova aparece sozinha na lista; até alguém marcá-la num perfil,
 *   só o dono a vê.
 */
class Permission
{
    public const POS_USE = 'pos.use';

    public const POS_CANCEL_ITEM = 'pos.cancel_item';

    public const POS_DISCOUNT = 'pos.discount';

    public const POS_CANCEL_SALE = 'pos.cancel_sale';

    public const POS_WITHDRAWAL = 'pos.withdrawal';

    public const POS_SEE_TOTALS = 'pos.see_totals';

    public const POS = [
        self::POS_USE => 'Usar a Frente de Caixa',
        self::POS_CANCEL_ITEM => 'Cancelar item ou a venda em andamento',
        self::POS_DISCOUNT => 'Dar desconto acima do desconto livre (até o máximo da loja)',
        self::POS_CANCEL_SALE => 'Cancelar venda finalizada',
        self::POS_WITHDRAWAL => 'Fazer sangria',
        self::POS_SEE_TOTALS => 'Ver os valores do caixa (sem isso, o fechamento é cego)',
    ];

    /** Fora da lista: o login, o caixa (é a permissão "Usar a Frente de Caixa") e a senha do caixa de cada um. */
    private const NOT_SCREENS = [Login::class, PointOfSale::class, PosPin::class];

    private static ?array $screens = null;

    /** Chave da permissão de uma tela (Resource ou Page do painel admin). */
    public static function screen(string $class): string
    {
        return 'tela.'.Str::kebab(class_basename($class));
    }

    /**
     * @return array<string, array{class: class-string, label: string, group: string}>
     */
    public static function screens(): array
    {
        if (self::$screens !== null) {
            return self::$screens;
        }

        $panel = Filament::getPanel('admin');
        $classes = array_diff(array_merge($panel->getPages(), $panel->getResources()), self::NOT_SCREENS);
        $screens = [];

        foreach ($classes as $class) {
            // Tela fora do menu pode dar nome e grupo próprios à permissão (permissionLabel/permissionGroup).
            $screens[self::screen($class)] = [
                'class' => $class,
                'label' => self::attempt(fn () => method_exists($class, 'permissionLabel') ? $class::permissionLabel() : null)
                    ?: self::attempt(fn () => $class::getNavigationLabel()) ?: Str::headline(class_basename($class)),
                'group' => self::attempt(fn () => method_exists($class, 'permissionGroup') ? $class::permissionGroup() : null)
                    ?: self::attempt(fn () => $class::getNavigationGroup()) ?: 'Geral',
            ];
        }

        uasort($screens, fn ($a, $b) => [$a['group'], $a['label']] <=> [$b['group'], $b['label']]);

        return self::$screens = $screens;
    }

    /** @return array<string, array<string, string>> grupo => [permissão => descrição] */
    public static function groups(): array
    {
        $groups = ['Caixa' => self::POS];

        foreach (self::screens() as $key => $screen) {
            $groups['Telas · '.$screen['group']][$key] = $screen['label'];
        }

        return $groups;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return array_merge(...array_values(self::groups()));
    }

    public static function exists(string $permission): bool
    {
        return isset(self::POS[$permission]) || isset(self::screens()[$permission]);
    }

    public static function label(string $permission): string
    {
        return self::all()[$permission] ?? $permission;
    }

    /** @return array<int, string> permissões de tela (o painel, fora o caixa) */
    public static function panel(): array
    {
        return array_keys(self::screens());
    }

    private static function attempt(callable $fn): ?string
    {
        try {
            $value = $fn();

            return is_string($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }
}
