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
        // Desconto que qualquer pessoa no caixa dá sem autorização (acima, só quem
        // tem a permissão "Dar desconto" ou com a senha de alguém que tenha).
        'free_discount_percent' => 0,
        // Abre a impressão do cupom (não fiscal) ao finalizar a venda.
        'auto_print_receipt' => true,
        // Textos do cupom.
        'receipt_header' => null,
        'receipt_footer' => 'Obrigado pela preferência!',
        // Largura da bobina da impressora térmica, em mm: 80 ou 58.
        'receipt_paper_width' => 80,
        // Esconde do menu os módulos de restaurante (mesas).
        'hide_restaurant_modules' => true,
        // Som de confirmação ao bipar um produto.
        'beep_on_scan' => true,
        // Etiqueta da balança (EAN-13 que começa com o prefixo): produto pelo
        // código de balança e o preço total ou o peso embutidos.
        'scale_enabled' => false,
        'scale_prefix' => '2',
        // Dígitos do código do produto logo depois do prefixo (4, 5 ou 6).
        'scale_code_length' => 4,
        // price = total em reais com 2 casas; weight = peso em kg com 3 casas.
        'scale_value_type' => 'price',
        // Validade: avisar lotes que vencem em até N dias.
        'expiry_alert_days' => 7,
        // Pix com QR na tela do PDV (copia e cola com o valor da venda).
        'pix_key' => null,
        'pix_merchant_name' => null,
        'pix_merchant_city' => null,
        // Cartão: pedir bandeira e NSU do comprovante da maquininha (conciliação).
        'card_ask_details' => false,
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

    /** Desconto livre no caixa, sem autorização (nunca acima do máximo da loja). */
    public function freeDiscountPercent(): float
    {
        return min($this->maxDiscountPercent(), max(0.0, (float) $this->get('free_discount_percent')));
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

    /** Largura da bobina (mm): 58 ou 80. Vale para cupom, DANFCE e fechamento de caixa. */
    public function paperWidth(): int
    {
        return (int) $this->get('receipt_paper_width') === 58 ? 58 : 80;
    }

    public function scaleLabel(): ?ScaleLabel
    {
        if (! $this->bool('scale_enabled')) {
            return null;
        }

        return new ScaleLabel(
            (string) $this->get('scale_prefix'),
            (int) $this->get('scale_code_length'),
            (string) $this->get('scale_value_type'),
        );
    }

    /** Chave Pix normalizada, se a loja configurou uma válida. */
    public function pixKey(): ?array
    {
        return PixBrCode::normalizeKey($this->get('pix_key'));
    }

    public function pixEnabled(): bool
    {
        return $this->pixKey() !== null && filled($this->get('pix_merchant_name')) && filled($this->get('pix_merchant_city'));
    }

    public function toArray(): array
    {
        return $this->values;
    }
}
