<?php

namespace App\Support;

/**
 * Arredondamento de dinheiro que não depende da versão do PHP.
 *
 * O round() do PHP 8.4 deixou de "pré-arredondar": 0,35 × 34,90 = 12,215 vira
 * 12,21 no 8.4 e 12,22 no 8.3 (o float é 12,21499...). Para preço × peso
 * usamos aritmética inteira (centavos × miligramas), arredondando meio para
 * cima, igual ao PDV no navegador.
 */
class Money
{
    /** Total da linha: preço unitário (R$) × quantidade (até 3 casas), em centavos inteiros. */
    public static function lineTotal(float $unitPrice, float $quantity): float
    {
        $cents = (int) round($unitPrice * 100);
        $milli = (int) round($quantity * 1000);
        $product = $cents * $milli;
        $negative = $product < 0;
        $rounded = intdiv(abs($product) + 500, 1000);

        return ($negative ? -$rounded : $rounded) / 100;
    }
}
