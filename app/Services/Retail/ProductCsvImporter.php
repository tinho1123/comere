<?php

namespace App\Services\Retail;

use App\Models\Company;
use App\Models\Product;
use App\Rules\Barcode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Importa a lista de produtos de um mercadinho a partir de um CSV
 * (o "Salvar como CSV" do Excel ou do Google Planilhas).
 *
 * - Aceita ";" ou "," como separador e arquivo em UTF-8 ou Windows-1252.
 * - Aceita números no formato brasileiro (1.234,56) ou americano (1234.56).
 * - Atualiza o produto quando o código de barras (ou, sem código, o nome)
 *   já existe na loja; senão cria um novo.
 */
class ProductCsvImporter
{
    public const TEMPLATE_HEADERS = ['nome', 'codigo_barras', 'preco_venda', 'preco_custo', 'estoque', 'estoque_minimo', 'ncm'];

    private const COLUMN_ALIASES = [
        'name' => ['nome', 'produto', 'descricao', 'name', 'item'],
        'barcode' => ['codigo_barras', 'codigo_de_barras', 'cod_barras', 'ean', 'gtin', 'barcode', 'codigo'],
        'price' => ['preco_venda', 'preco', 'venda', 'valor', 'valor_venda', 'price'],
        'cost' => ['preco_custo', 'custo', 'valor_custo', 'cost'],
        'quantity' => ['estoque', 'quantidade', 'qtd', 'qtde', 'stock', 'quantity'],
        'min_stock' => ['estoque_minimo', 'minimo', 'min_stock'],
        'ncm' => ['ncm', 'codigo_ncm'],
    ];

    /**
     * @return array{created: int, updated: int, skipped: int, errors: array<int, string>}
     */
    public function import(Company $company, string $path, int $defaultCategoryId): array
    {
        $rows = $this->readRows($path);
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];

        if ($rows === []) {
            $result['errors'][] = 'O arquivo está vazio.';

            return $result;
        }

        $map = $this->mapHeader(array_shift($rows));

        if (! isset($map['name']) || ! isset($map['price'])) {
            $result['errors'][] = 'O arquivo precisa ter pelo menos as colunas "nome" e "preco_venda". Baixe o modelo para conferir.';

            return $result;
        }

        $seenBarcodes = [];

        DB::transaction(function () use ($company, $rows, $map, $defaultCategoryId, &$result, &$seenBarcodes) {
            foreach ($rows as $index => $row) {
                $line = $index + 2; // +1 do cabeçalho, +1 porque planilha conta a partir de 1

                if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $name = trim((string) ($row[$map['name']] ?? ''));
                $barcode = isset($map['barcode']) ? Barcode::normalize($row[$map['barcode']] ?? null) : null;
                $price = self::parseNumber($row[$map['price']] ?? null);
                $cost = isset($map['cost']) ? self::parseNumber($row[$map['cost']] ?? null) : null;
                $quantity = isset($map['quantity']) ? self::parseNumber($row[$map['quantity']] ?? null) : null;
                $minStock = isset($map['min_stock']) ? self::parseNumber($row[$map['min_stock']] ?? null) : null;
                $ncm = isset($map['ncm']) ? preg_replace('/\D/', '', (string) ($row[$map['ncm']] ?? '')) : '';

                if ($name === '') {
                    $result['errors'][] = "Linha {$line}: sem nome do produto.";
                    $result['skipped']++;

                    continue;
                }

                if ($price === null || $price < 0) {
                    $result['errors'][] = "Linha {$line} ({$name}): preço de venda inválido.";
                    $result['skipped']++;

                    continue;
                }

                if ($barcode !== null && $error = $this->barcodeError($barcode)) {
                    $result['errors'][] = "Linha {$line} ({$name}): {$error}";
                    $result['skipped']++;

                    continue;
                }

                if ($ncm !== '' && strlen($ncm) !== 8) {
                    $result['errors'][] = "Linha {$line} ({$name}): NCM deve ter 8 números.";
                    $result['skipped']++;

                    continue;
                }

                if ($barcode !== null && isset($seenBarcodes[$barcode])) {
                    $result['errors'][] = "Linha {$line} ({$name}): código {$barcode} repetido no arquivo (já usado na linha {$seenBarcodes[$barcode]}).";
                    $result['skipped']++;

                    continue;
                }

                if ($barcode !== null) {
                    $seenBarcodes[$barcode] = $line;
                }

                $product = $barcode !== null
                    ? Product::findByBarcode($company->id, $barcode)
                    : Product::where('company_id', $company->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

                $attributes = [
                    'name' => mb_substr($name, 0, 255),
                    'barcode' => $barcode,
                    'amount' => $price,
                    'discounts' => 0,
                    'total_amount' => $price,
                ];

                if ($cost !== null) {
                    $attributes['cost'] = $cost;
                }

                if ($quantity !== null) {
                    $attributes['quantity'] = max(0, (int) round($quantity));
                }

                if ($minStock !== null) {
                    $attributes['min_stock'] = max(0, (int) round($minStock));
                }

                if ($ncm !== '') {
                    $attributes['ncm'] = $ncm;
                }

                if ($product) {
                    $product->fill($attributes)->save();
                    $result['updated']++;

                    continue;
                }

                $product = new Product(array_merge([
                    'uuid' => (string) Str::uuid(),
                    'description' => '',
                    'quantity' => 0,
                    'category_id' => $defaultCategoryId,
                    'active' => true,
                ], $attributes));
                $product->company_id = $company->id;
                $product->save();
                $result['created']++;
            }
        });

        return $result;
    }

    public static function templateCsv(): string
    {
        $lines = [
            implode(';', self::TEMPLATE_HEADERS),
            'Arroz Tipo 1 5kg;7891234567895;27,90;21,50;40;10;10063021',
            'Feijão Carioca 1kg;;8,49;6,20;60;15;07133319',
        ];

        // BOM para o Excel abrir os acentos certos.
        return "\xEF\xBB\xBF".implode("\r\n", $lines)."\r\n";
    }

    /**
     * "1.234,56" → 1234.56 · "12,5" → 12.5 · "12.50" → 12.5 · "R$ 3,99" → 3.99
     */
    public static function parseNumber(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }

        $value = preg_replace('/[^\d,.\-]/', '', (string) $value);

        if ($value === '' || $value === '-') {
            return null;
        }

        if (str_contains($value, ',')) {
            // Vírgula é decimal no padrão brasileiro; pontos são milhares.
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        } elseif (substr_count($value, '.') > 1) {
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private function barcodeError(string $barcode): ?string
    {
        $error = null;

        (new Barcode)->validate('barcode', $barcode, function (string $message) use (&$error) {
            $error = $message;
        });

        return $error;
    }

    /**
     * @return array<string, int> campo => índice da coluna
     */
    private function mapHeader(array $header): array
    {
        $map = [];

        foreach ($header as $index => $column) {
            $key = Str::of((string) $column)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();

            foreach (self::COLUMN_ALIASES as $field => $aliases) {
                if (! isset($map[$field]) && in_array($key, $aliases, true)) {
                    $map[$field] = $index;
                }
            }
        }

        return $map;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function readRows(string $path): array
    {
        $content = (string) file_get_contents($path);
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content);

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split('/\r\n|\n|\r/', trim($content));
        $first = $lines[0] ?? '';
        $delimiter = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, implode("\n", $lines));
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }
}
