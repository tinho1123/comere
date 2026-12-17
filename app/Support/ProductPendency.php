<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pendências de cadastro que travam ou atrapalham a venda no balcão.
 * A mesma regra conta os itens no checklist de abertura e filtra a lista
 * de produtos para onde o checklist leva — o número e a lista batem.
 */
class ProductPendency
{
    public const NO_PRICE = 'sem_preco';

    public const NO_NCM = 'sem_ncm';

    public const WEIGHED_WITHOUT_SCALE_CODE = 'peso_sem_balanca';

    public const NO_STOCK = 'sem_estoque';

    public static function options(): array
    {
        return [
            self::NO_PRICE => 'Sem preço de venda',
            self::NO_NCM => 'Sem NCM (não sai na NFC-e)',
            self::WEIGHED_WITHOUT_SCALE_CODE => 'Por quilo sem código da balança',
            self::NO_STOCK => 'Sem estoque',
        ];
    }

    /** Só produtos ativos: os inativos não aparecem no balcão. */
    public static function apply(Builder $query, ?string $pendency): Builder
    {
        return match ($pendency) {
            self::NO_PRICE => $query->where('active', true)
                ->where(fn ($q) => $q->whereNull('total_amount')->orWhere('total_amount', '<=', 0))
                ->where(fn ($q) => $q->whereNull('amount')->orWhere('amount', '<=', 0)),
            self::NO_NCM => $query->where('active', true)
                ->where(fn ($q) => $q->whereNull('ncm')->orWhereRaw('LENGTH(ncm) <> 8')),
            self::WEIGHED_WITHOUT_SCALE_CODE => $query->where('active', true)
                ->where('unit_type', Product::KG)->whereNull('scale_code'),
            self::NO_STOCK => $query->where('active', true)->where('quantity', '<=', 0),
            default => $query,
        };
    }

    public static function count(int $companyId, string $pendency): int
    {
        return self::apply(Product::where('company_id', $companyId), $pendency)->count();
    }
}
