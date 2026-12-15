<?php

namespace App\Support;

use App\Rules\Barcode;

/**
 * Etiqueta impressa pela balança (Toledo, Filizola, Urano...): um EAN-13
 * que começa com o prefixo (normalmente "2"), seguido do código do produto
 * na balança e do preço total ou do peso, e o dígito verificador.
 *
 *   2 CCCC VVVVVVV D   (código com 4 dígitos, valor com 7)
 *   2 CCCCC VVVVVV D   (código com 5, valor com 6)
 *   2 CCCCCC VVVVV D   (código com 6, valor com 5)
 *
 * O valor é o preço em centavos ("price") ou o peso em gramas ("weight").
 * Os dígitos que sobram à esquerda do valor costumam ser zero.
 */
class ScaleLabel
{
    public const VALUE_PRICE = 'price';

    public const VALUE_WEIGHT = 'weight';

    public function __construct(
        public readonly string $prefix = '2',
        public readonly int $codeLength = 4,
        public readonly string $valueType = self::VALUE_PRICE,
    ) {}

    /**
     * @return array{code: int, value: float}|null value: reais (price) ou kg (weight)
     */
    public function parse(string $raw): ?array
    {
        $digits = trim($raw);

        if (! preg_match('/^\d{13}$/', $digits) || $this->prefix === '' || ! str_starts_with($digits, $this->prefix)) {
            return null;
        }

        if (! Barcode::hasValidCheckDigit($digits)) {
            return null;
        }

        $start = strlen($this->prefix);
        $codeLength = max(1, min(6, $this->codeLength));
        $valueLength = 12 - $start - $codeLength;

        if ($valueLength < 4) {
            return null;
        }

        $code = (int) substr($digits, $start, $codeLength);
        $raw = (int) substr($digits, $start + $codeLength, $valueLength);

        if ($code < 1 || $raw < 1) {
            return null;
        }

        return [
            'code' => $code,
            'value' => $this->valueType === self::VALUE_WEIGHT ? round($raw / 1000, 3) : round($raw / 100, 2),
        ];
    }

    /** Monta uma etiqueta (para testes e para a tela de exemplo). */
    public function make(int $code, float $value): string
    {
        $start = strlen($this->prefix);
        $valueLength = 12 - $start - $this->codeLength;
        $raw = $this->valueType === self::VALUE_WEIGHT ? (int) round($value * 1000) : (int) round($value * 100);
        $body = $this->prefix.str_pad((string) $code, $this->codeLength, '0', STR_PAD_LEFT).str_pad((string) $raw, $valueLength, '0', STR_PAD_LEFT);

        return $body.Barcode::checkDigitFor($body);
    }
}
