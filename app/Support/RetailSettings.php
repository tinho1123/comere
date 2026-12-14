<?php

namespace App\Support;

/**
 * Parâmetros do módulo Varejo (mercadinho, mercearia, loja de balcão).
 *
 * Ficam em companies.retail_settings (JSON). Toda chave tem um padrão aqui,
 * então uma empresa que nunca abriu a tela de configuração já funciona com
 * um comportamento seguro.
 */
class RetailSettings
{
    public const DEFAULTS = [
        // Exige caixa aberto para vender no PDV (recomendado: conferência no fim do dia).
        'require_open_register' => true,
        // Mostra a opção "Fiado" no PDV.
        'allow_favored' => true,
        // Dias para vencimento do fiado lançado pelo PDV.
        'favored_due_days' => 30,
        // Impede vender mais do que há em estoque.
        'block_without_stock' => true,
        // Permite dar desconto no PDV, até o percentual máximo.
        'allow_discount' => true,
        'max_discount_percent' => 10,
        // Abre a impressão do cupom (não fiscal) ao finalizar a venda.
        'auto_print_receipt' => true,
        // Textos do cupom.
        'receipt_header' => null,
        'receipt_footer' => 'Obrigado pela preferência!',
        // Esconde do menu os módulos de restaurante (mesas).
        'hide_restaurant_modules' => true,
        // Som de confirmação ao bipar um produto.
        'beep_on_scan' => true,
    ];

    private array $values;

    public function __construct(?array $values = [])
    {
        $this->values = array_merge(self::DEFAULTS, array_intersect_key($values ?? [], self::DEFAULTS));
    }

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function bool(string $key): bool
    {
        return (bool) $this->get($key);
    }

    public function maxDiscountPercent(): float
    {
        if (! $this->bool('allow_discount')) {
            return 0.0;
        }

        return max(0.0, min(100.0, (float) $this->get('max_discount_percent')));
    }

    public function favoredDueDays(): int
    {
        return max(1, (int) $this->get('favored_due_days'));
    }

    public function toArray(): array
    {
        return $this->values;
    }
}
