<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Código de barras de produto.
 *
 * - Números com 8, 12, 13 ou 14 dígitos são tratados como GTIN (EAN-8,
 *   UPC-A, EAN-13, GTIN-14) e precisam ter o dígito verificador correto —
 *   pega erro de digitação no cadastro manual.
 * - Qualquer outro formato (letras e números, até 32 caracteres) é aceito
 *   como código interno, para produto sem EAN oficial (fabricação própria).
 */
class Barcode implements ValidationRule
{
    public const GTIN_LENGTHS = [8, 12, 13, 14];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $code = self::normalize($value);

        if ($code === null) {
            return;
        }

        if (! preg_match('/^[A-Za-z0-9\-]{1,32}$/', $code)) {
            $fail('O código de barras deve ter apenas letras, números ou hífen (até 32 caracteres).');

            return;
        }

        if (self::looksLikeGtin($code) && ! self::hasValidCheckDigit($code)) {
            $fail('Código de barras inválido: o dígito verificador não confere. Confira se foi digitado certo.');
        }
    }

    public static function normalize(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $code = preg_replace('/\s+/', '', (string) $value);

        return $code === '' ? null : $code;
    }

    public static function looksLikeGtin(string $code): bool
    {
        return ctype_digit($code) && in_array(strlen($code), self::GTIN_LENGTHS, true);
    }

    public static function hasValidCheckDigit(string $code): bool
    {
        if (! ctype_digit($code) || strlen($code) < 2) {
            return false;
        }

        return self::checkDigitFor(substr($code, 0, -1)) === (int) substr($code, -1);
    }

    /** Dígito verificador GTIN para o código sem o dígito final. */
    public static function checkDigitFor(string $body): int
    {
        $sum = 0;

        // Da direita para a esquerda, pesos alternados 3 e 1.
        foreach (array_reverse(array_map('intval', str_split($body))) as $i => $digit) {
            $sum += $digit * ($i % 2 === 0 ? 3 : 1);
        }

        return (10 - ($sum % 10)) % 10;
    }
}
