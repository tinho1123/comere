<?php

namespace App\Services\Retail;

use App\Models\Company;
use App\Models\Product;
use App\Rules\Barcode;
use App\Support\Money;
use App\Support\ScaleLabel;

/**
 * Explica, em português de balcão, o que o leitor de código de barras leu:
 * produto achado, etiqueta da balança (com a conta do peso e do preço) ou o
 * motivo de não achar nada — e o que mexer para resolver.
 *
 * Usa a mesma regra do caixa (código de barras, depois etiqueta da balança).
 */
class CounterDiagnosis
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const ERROR = 'error';

    /** Peso acima disso numa etiqueta é quase sempre configuração errada. */
    private const PLAUSIBLE_KG = 50;

    /**
     * @return array{status: string, title: string, lines: array<int, string>}
     */
    public function inspect(Company $company, string $raw): array
    {
        $code = trim($raw);

        if ($code === '') {
            return $this->result(self::ERROR, 'Nada foi lido', ['Clique no campo e bipe de novo.']);
        }

        if (preg_match('/[^0-9A-Za-z\-]/', $code)) {
            return $this->result(self::ERROR, 'O leitor mandou caracteres estranhos', [
                "Leitura: \"{$code}\".",
                'Costuma ser o idioma do teclado configurado no leitor. No manual dele, procure o código de configuração "Brazil (ABNT2)" ou "USA" e bipe de novo.',
            ]);
        }

        $settings = $company->retailSettings();
        $digits = Barcode::normalize($code);

        if ($product = Product::findByBarcode($company->id, $digits)) {
            return $this->result($product->active ? self::OK : self::WARN, $product->name, array_filter([
                'Código '.$digits.' · '.$this->money($product->salePrice()).($product->unit_type === Product::KG ? ' o kg' : ''),
                $product->active ? 'O caixa vai achar este produto.' : 'O produto está inativo: o caixa não vende. Ative no cadastro.',
            ]));
        }

        $prefix = (string) $settings->get('scale_prefix') ?: '2';

        if (preg_match('/^\d{13}$/', $digits) && str_starts_with($digits, $prefix)) {
            return $this->scaleLabel($company, $digits);
        }

        if (preg_match('/^\d+$/', $digits) && in_array(strlen($digits), [8, 12, 13, 14], true)) {
            if (! Barcode::hasValidCheckDigit($digits)) {
                return $this->result(self::ERROR, 'Leitura com erro', [
                    "Leitura: {$digits}. O último número (dígito verificador) não confere.",
                    'O leitor leu errado: bipe de novo, mais devagar ou com a etiqueta esticada.',
                ]);
            }

            return $this->result(self::WARN, 'Leitura certa, produto não cadastrado', [
                "Código {$digits} lido sem erro, mas nenhum produto da loja tem esse código.",
                'Cadastre o produto ou importe a planilha com a coluna "codigo_barras".',
            ]);
        }

        return $this->result(self::WARN, 'Nenhum produto com esse código', [
            "Leitura: {$code}.",
            'Confira se o código está no cadastro do produto.',
        ]);
    }

    private function scaleLabel(Company $company, string $digits): array
    {
        $settings = $company->retailSettings();

        if (! Barcode::hasValidCheckDigit($digits)) {
            return $this->result(self::ERROR, 'Etiqueta lida com erro', [
                "Leitura: {$digits}. O dígito verificador não confere.",
                'Bipe de novo. Se repetir em toda etiqueta, a balança pode estar imprimindo sem o dígito verificador: confira no manual dela.',
            ]);
        }

        $scale = $settings->scaleLabel();

        if (! $scale) {
            return $this->result(self::WARN, 'Parece etiqueta de balança, mas a balança está desligada', [
                "Leitura: {$digits} (começa com {$settings->get('scale_prefix')}).",
                'Ligue "Ler etiquetas da balança no PDV" em Configurações do Varejo para o caixa ler o peso ou o preço da etiqueta.',
            ]);
        }

        $label = $scale->parse($digits);

        if (! $label) {
            return $this->result(self::WARN, 'Etiqueta sem código ou sem valor', [
                "Leitura: {$digits}. Com a configuração atual ({$scale->codeLength} dígitos de código), o código ou o valor da etiqueta deu zero.",
                'Confira "Dígitos do código do produto" em Configurações do Varejo.',
            ]);
        }

        $product = $this->productByScaleCode($company, $label['code']);

        if (! $product) {
            $lines = ["Leitura: {$digits} → código {$label['code']} na balança (configurado com {$scale->codeLength} dígitos)."];
            $guess = $this->guessConfiguration($company, $digits, $scale);

            $lines[] = $guess
                ?? "Nenhum produto ativo tem o código de balança {$label['code']}. Coloque esse número no campo \"Código da balança\" do produto (o mesmo cadastrado na balança).";

            return $this->result(self::WARN, 'Etiqueta lida, produto não encontrado', $lines);
        }

        $price = round($product->salePrice(), 2);

        if ($scale->valueType === ScaleLabel::VALUE_WEIGHT) {
            $kg = $label['value'];
            $total = Money::lineTotal($price, $kg);
            $lines = [$this->kg($kg).' × '.$this->money($price).' o kg = '.$this->money($total)];
        } else {
            $total = $label['value'];
            $kg = $price > 0 ? round($total / $price, 3) : 0.0;
            $lines = ['Total da etiqueta '.$this->money($total).' ÷ '.$this->money($price).' o kg = '.$this->kg($kg)];
        }

        $lines[] = 'Código '.$label['code'].' na balança · confira com o que está impresso na etiqueta.';

        if ($kg > self::PLAUSIBLE_KG || $kg <= 0) {
            $other = $scale->valueType === ScaleLabel::VALUE_WEIGHT ? 'o preço total' : 'o peso';
            $lines[] = "Peso fora do normal: a etiqueta deve trazer {$other}. Troque \"A etiqueta traz\" em Configurações do Varejo.";

            return $this->result(self::WARN, $product->name, $lines);
        }

        return $this->result(self::OK, $product->name, $lines);
    }

    /** Tenta as outras configurações de balança e diz qual acharia um produto. */
    private function guessConfiguration(Company $company, string $digits, ScaleLabel $current): ?string
    {
        foreach ([4, 5, 6] as $length) {
            if ($length === $current->codeLength) {
                continue;
            }

            $label = (new ScaleLabel($current->prefix, $length, $current->valueType))->parse($digits);

            if ($label && $product = $this->productByScaleCode($company, $label['code'])) {
                return "Com o código de {$length} dígitos, esta etiqueta seria \"{$product->name}\" (código {$label['code']}). "
                    ."Troque \"Dígitos do código do produto\" para {$length} em Configurações do Varejo.";
            }
        }

        return null;
    }

    private function productByScaleCode(Company $company, int $code): ?Product
    {
        return Product::where('company_id', $company->id)->where('scale_code', $code)->where('active', true)->first();
    }

    private function money(float $value): string
    {
        return 'R$ '.number_format($value, 2, ',', '.');
    }

    private function kg(float $value): string
    {
        return number_format($value, 3, ',', '.').' kg';
    }

    private function result(string $status, string $title, array $lines): array
    {
        return ['status' => $status, 'title' => $title, 'lines' => array_values($lines)];
    }
}
