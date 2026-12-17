<?php

namespace App\Support;

/**
 * Catálogo de permissões da loja (RBAC). As permissões são fixas no código;
 * os perfis (store_roles) de cada loja escolhem quais têm.
 *
 * Cada tela do painel admin declara a permissão que exige
 * (App\Filament\Concerns\RequiresPermission), e o teste
 * PanelPermissionCoverageTest garante que nenhuma tela fique sem.
 */
class Permission
{
    // Caixa
    public const POS_USE = 'pos.use';

    public const POS_CANCEL_ITEM = 'pos.cancel_item';

    public const POS_DISCOUNT = 'pos.discount';

    public const POS_CANCEL_SALE = 'pos.cancel_sale';

    public const POS_WITHDRAWAL = 'pos.withdrawal';

    public const POS_SEE_TOTALS = 'pos.see_totals';

    // Vendas e atendimento
    public const SALES_VIEW = 'sales.view';

    public const CLIENTS_MANAGE = 'clients.manage';

    public const DELIVERIES_MANAGE = 'deliveries.manage';

    public const TABLES_MANAGE = 'tables.manage';

    // Produtos e estoque
    public const PRODUCTS_MANAGE = 'products.manage';

    public const STOCK_MANAGE = 'stock.manage';

    // Administração
    public const FISCAL_MANAGE = 'fiscal.manage';

    public const SETTINGS_MANAGE = 'settings.manage';

    public const USERS_MANAGE = 'users.manage';

    /** @return array<string, array<string, string>> grupo => [permissão => descrição] */
    public static function groups(): array
    {
        return [
            'Caixa' => [
                self::POS_USE => 'Usar a Frente de Caixa',
                self::POS_CANCEL_ITEM => 'Cancelar item ou a venda em andamento',
                self::POS_DISCOUNT => 'Dar desconto acima do limite livre (até o máximo da loja)',
                self::POS_CANCEL_SALE => 'Cancelar venda finalizada',
                self::POS_WITHDRAWAL => 'Fazer sangria',
                self::POS_SEE_TOTALS => 'Ver os valores do caixa (sem isso, o fechamento é cego)',
            ],
            'Vendas e atendimento' => [
                self::SALES_VIEW => 'Pedidos, vendas, caixas fechados e relatórios',
                self::CLIENTS_MANAGE => 'Clientes e fiado',
                self::DELIVERIES_MANAGE => 'Entregas, motoristas e taxas de entrega',
                self::TABLES_MANAGE => 'Mesas e comandas',
            ],
            'Produtos e estoque' => [
                self::PRODUCTS_MANAGE => 'Produtos, preços, categorias, cupons e importação',
                self::STOCK_MANAGE => 'Estoque, fornecedores, entrada de notas, perdas e validades',
            ],
            'Administração' => [
                self::FISCAL_MANAGE => 'Nota fiscal (NFC-e): configuração e notas emitidas',
                self::SETTINGS_MANAGE => 'Configurações da loja e do varejo',
                self::USERS_MANAGE => 'Usuários e perfis de acesso',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return array_merge(...array_values(self::groups()));
    }

    public static function exists(string $permission): bool
    {
        return array_key_exists($permission, self::all());
    }

    public static function label(string $permission): string
    {
        return self::all()[$permission] ?? $permission;
    }

    /** Permissões que abrem alguma tela do painel (o caixa é tela cheia à parte). */
    public static function panel(): array
    {
        return array_values(array_filter(array_keys(self::all()), fn ($p) => ! str_starts_with($p, 'pos.')));
    }

    /**
     * Perfis que toda loja recebe. O Dono tem tudo e não pode ser editado.
     *
     * @return array<string, array{name: string, description: string, owner: bool, permissions: array<int, string>}>
     */
    public static function defaultRoles(): array
    {
        $pos = [self::POS_USE, self::POS_CANCEL_ITEM, self::POS_DISCOUNT, self::POS_CANCEL_SALE, self::POS_WITHDRAWAL, self::POS_SEE_TOTALS];

        return [
            'owner' => [
                'name' => 'Dono',
                'description' => 'Acesso a tudo. Não pode ser alterado.',
                'owner' => true,
                'permissions' => array_keys(self::all()),
            ],
            'manager' => [
                'name' => 'Gerente',
                'description' => 'Toca a loja no dia a dia e autoriza o caixa. Não mexe em configurações nem usuários.',
                'owner' => false,
                'permissions' => array_merge($pos, [
                    self::SALES_VIEW, self::CLIENTS_MANAGE, self::DELIVERIES_MANAGE, self::TABLES_MANAGE,
                    self::PRODUCTS_MANAGE, self::STOCK_MANAGE, self::FISCAL_MANAGE,
                ]),
            ],
            'cashier' => [
                'name' => 'Operador de caixa',
                'description' => 'Só a Frente de Caixa. Cancelar, sangria e desconto pedem a senha de quem pode.',
                'owner' => false,
                'permissions' => [self::POS_USE],
            ],
            'stock' => [
                'name' => 'Estoquista',
                'description' => 'Produtos, preços e estoque.',
                'owner' => false,
                'permissions' => [self::PRODUCTS_MANAGE, self::STOCK_MANAGE],
            ],
        ];
    }
}
