<?php

namespace App\Services\Retail;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Rules\Barcode;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;

/**
 * Importa o cadastro de produtos de um mercadinho a partir de uma planilha:
 * .xlsx (Excel, Google Planilhas) ou CSV.
 *
 * - Atualiza o produto quando o código de barras (ou, sem código, o nome)
 *   já existe na loja; senão cria um novo. Célula vazia nunca apaga o que
 *   já está cadastrado.
 * - Aceita números no formato brasileiro (1.234,56) ou americano (1234.56),
 *   CSV com ";" ou "," e em UTF-8 ou Windows-1252.
 * - Com $dryRun, confere tudo e desfaz: nada é gravado.
 */
class ProductSheetImporter
{
    public const MAX_ROWS = 5000;

    public const TEMPLATE_HEADERS = [
        'nome', 'codigo_barras', 'preco_venda', 'preco_custo', 'estoque', 'estoque_minimo',
        'unidade', 'codigo_balanca', 'controla_validade', 'categoria',
        'ncm', 'cest', 'cfop', 'csosn_cst', 'origem',
    ];

    private const COLUMN_ALIASES = [
        'name' => ['nome', 'produto', 'descricao', 'name', 'item'],
        'barcode' => ['codigo_barras', 'codigo_de_barras', 'cod_barras', 'ean', 'gtin', 'barcode', 'codigo'],
        'price' => ['preco_venda', 'preco', 'venda', 'valor', 'valor_venda', 'price'],
        'cost' => ['preco_custo', 'custo', 'valor_custo', 'cost'],
        'quantity' => ['estoque', 'quantidade', 'qtd', 'qtde', 'stock', 'quantity'],
        'min_stock' => ['estoque_minimo', 'minimo', 'min_stock'],
        'unit' => ['unidade', 'un', 'und', 'unit', 'vendido_por', 'tipo_venda'],
        'scale_code' => ['codigo_balanca', 'codigo_da_balanca', 'cod_balanca', 'plu'],
        'tracks_expiry' => ['controla_validade', 'perecivel'],
        'category' => ['categoria', 'category', 'secao', 'departamento'],
        'ncm' => ['ncm', 'codigo_ncm'],
        'cest' => ['cest'],
        'cfop' => ['cfop'],
        'tax_code' => ['csosn_cst', 'cst_csosn', 'csosn', 'cst'],
        'origin' => ['origem', 'origin'],
    ];

    private const KG_WORDS = ['kg', 'quilo', 'kilo', 'quilos', 'kilos', 'peso', 'k'];

    private const UNIT_WORDS = ['un', 'und', 'unid', 'unidade', 'u', 'pc', 'pca', 'peca', 'cx', 'caixa', 'pct', 'pacote'];

    /** @var array<string, int|null> nome normalizado => id */
    private array $categories = [];

    /**
     * @return array{created: int, updated: int, skipped: int, errors: array<int, string>, notes: array<int, string>, dry_run: bool}
     */
    public function import(Company $company, string $path, int $defaultCategoryId, bool $dryRun = false): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [], 'notes' => [], 'dry_run' => $dryRun];

        try {
            $rows = $this->readRows($path);
        } catch (ImportFileException $e) {
            $result['errors'][] = $e->getMessage();

            return $result;
        }

        if ($rows === []) {
            $result['errors'][] = 'O arquivo está vazio.';

            return $result;
        }

        $map = $this->mapHeader(array_shift($rows));

        if (! isset($map['name'])) {
            $result['errors'][] = 'O arquivo precisa ter a coluna "nome" (e "preco_venda" para produtos novos). Baixe o modelo para conferir.';

            return $result;
        }

        if (count($rows) > self::MAX_ROWS) {
            $result['errors'][] = 'O arquivo tem '.count($rows).' linhas. O limite é '.self::MAX_ROWS.' por vez: divida em mais de um arquivo.';

            return $result;
        }

        $this->categories = ProductsCategories::query()->get(['id', 'name'])
            ->mapWithKeys(fn ($c) => [$this->key($c->name) => $c->id])->all();

        $seen = ['barcode' => [], 'scale_code' => []];

        DB::beginTransaction();

        try {
            foreach ($rows as $index => $row) {
                $this->importRow($company, $row, $index + 2, $map, $defaultCategoryId, $seen, $result);
            }

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return $result;
    }

    private function importRow(Company $company, array $row, int $line, array $map, int $defaultCategoryId, array &$seen, array &$result): void
    {
        $cell = fn (string $field) => isset($map[$field]) ? ($row[$map[$field]] ?? null) : null;
        $filled = fn (string $field) => trim((string) $this->text($cell($field))) !== '';

        if (count(array_filter($row, fn ($v) => trim((string) $this->text($v)) !== '')) === 0) {
            return;
        }

        $name = trim((string) $this->text($cell('name')));
        $label = $name === '' ? "Linha {$line}" : "Linha {$line} ({$name})";
        $fail = function (string $message) use (&$result, $label) {
            $result['errors'][] = "{$label}: {$message}";
            $result['skipped']++;
        };

        if ($name === '') {
            $fail('sem nome do produto.');

            return;
        }

        // Código de barras
        $barcode = null;
        if ($filled('barcode')) {
            $raw = $cell('barcode');

            if (is_string($raw) && preg_match('/^\s*\d+([.,]\d+)?\s*e\s*\+?\s*\d+\s*$/i', $raw)) {
                $fail("o código de barras \"{$raw}\" foi salvo pelo Excel em notação científica e perdeu números. Use a planilha .xlsx, ou formate a coluna como Texto antes de salvar em CSV.");

                return;
            }

            $barcode = Barcode::normalize(is_float($raw) || is_int($raw) ? sprintf('%.0f', $raw) : $raw);

            if ($error = $this->barcodeError($barcode)) {
                $fail($error);

                return;
            }

            if (isset($seen['barcode'][$barcode])) {
                $fail("código {$barcode} repetido no arquivo (já usado na linha {$seen['barcode'][$barcode]}).");

                return;
            }
        }

        // Unidade
        $unit = null;
        if ($filled('unit')) {
            $unit = $this->parseUnit($cell('unit'));

            if ($unit === null) {
                $fail('unidade "'.$this->text($cell('unit')).'" não reconhecida. Use "un" ou "kg".');

                return;
            }
        }

        $product = $this->findProduct($company, $barcode, $name);
        $isKg = ($unit ?? $product?->unit_type ?? Product::UNIT) === Product::KG;

        // Preço
        $price = $filled('price') ? self::parseNumber($cell('price')) : null;
        if ($filled('price') && ($price === null || $price < 0)) {
            $fail('preço de venda inválido.');

            return;
        }
        if ($price === null && ! $product) {
            $fail('preço de venda vazio. Ele é obrigatório para produto novo.');

            return;
        }

        $cost = $filled('cost') ? self::parseNumber($cell('cost')) : null;
        if ($filled('cost') && ($cost === null || $cost < 0)) {
            $fail('preço de custo inválido.');

            return;
        }

        // Estoque: 3 casas para produto por quilo, inteiro por unidade.
        $quantity = $filled('quantity') ? self::parseNumber($cell('quantity'), 3) : null;
        if ($filled('quantity') && ($quantity === null || $quantity < 0)) {
            $fail('estoque inválido.');

            return;
        }
        if ($quantity !== null && ! $isKg && fmod($quantity, 1.0) !== 0.0) {
            $fail('estoque com fração ('.$this->text($cell('quantity')).') só vale para produto vendido por quilo. Preencha a coluna "unidade" com kg.');

            return;
        }

        $minStock = $filled('min_stock') ? self::parseNumber($cell('min_stock')) : null;
        if ($filled('min_stock') && ($minStock === null || $minStock < 0)) {
            $fail('estoque mínimo inválido.');

            return;
        }

        // Código da balança (PLU)
        $scaleCode = null;
        if ($filled('scale_code')) {
            $digits = $this->digits($cell('scale_code'));
            $scaleCode = $digits === '' ? 0 : (int) $digits;

            if ($scaleCode < 1 || $scaleCode > 999999) {
                $fail('código da balança deve ser um número de 1 a 999999.');

                return;
            }

            if (isset($seen['scale_code'][$scaleCode])) {
                $fail("código da balança {$scaleCode} repetido no arquivo (já usado na linha {$seen['scale_code'][$scaleCode]}).");

                return;
            }

            $owner = Product::where('company_id', $company->id)->where('scale_code', $scaleCode)
                ->when($product, fn ($q) => $q->whereKeyNot($product->id))->value('name');

            if ($owner !== null) {
                $fail("código da balança {$scaleCode} já é do produto \"{$owner}\".");

                return;
            }
        }

        $tracksExpiry = null;
        if ($filled('tracks_expiry')) {
            $tracksExpiry = $this->parseBool($cell('tracks_expiry'));

            if ($tracksExpiry === null) {
                $fail('"controla_validade" deve ser sim ou não.');

                return;
            }
        }

        // Fiscal. O Excel tira o zero da frente: NCM 07133319 vira 7133319.
        $ncm = $filled('ncm') ? $this->digits($cell('ncm')) : null;
        if ($ncm !== null && strlen($ncm) === 7) {
            $ncm = '0'.$ncm;
        }
        if ($ncm !== null && strlen($ncm) !== 8) {
            $fail('NCM deve ter 8 números.');

            return;
        }

        $cest = $filled('cest') ? $this->digits($cell('cest')) : null;
        if ($cest !== null && strlen($cest) === 6) {
            $cest = '0'.$cest;
        }
        if ($cest !== null && strlen($cest) !== 7) {
            $fail('CEST deve ter 7 números.');

            return;
        }

        $cfop = $filled('cfop') ? $this->digits($cell('cfop')) : null;
        if ($cfop !== null && ! preg_match('/^[5-7]\d{3}$/', $cfop)) {
            $fail('CFOP de venda deve ter 4 números e começar com 5, 6 ou 7 (ex.: 5102).');

            return;
        }

        $taxCode = $filled('tax_code') ? $this->digits($cell('tax_code')) : null;
        if ($taxCode !== null && strlen($taxCode) === 1) {
            $taxCode = '0'.$taxCode;
        }
        if ($taxCode !== null && ! in_array(strlen($taxCode), [2, 3], true)) {
            $fail('CSOSN tem 3 números (ex.: 102) e CST tem 2 (ex.: 00).');

            return;
        }

        $origin = $filled('origin') ? $this->digits($cell('origin')) : null;
        if ($origin !== null && ! preg_match('/^[0-8]$/', $origin)) {
            $fail('origem deve ser um número de 0 a 8 (0 = nacional).');

            return;
        }

        // Categoria: só as que já existem (são compartilhadas entre as lojas).
        $categoryId = null;
        if ($filled('category')) {
            $categoryName = trim((string) $this->text($cell('category')));
            $categoryId = $this->categories[$this->key($categoryName)] ?? null;

            if ($categoryId === null) {
                $result['notes'][] = "{$label}: categoria \"{$categoryName}\" não existe. ".($product ? 'Ficou a que o produto já tinha.' : 'Ficou a categoria escolhida na importação.');
            }
        }

        // Tudo certo: grava só o que veio preenchido.
        if ($barcode !== null) {
            $seen['barcode'][$barcode] = $line;
        }
        if ($scaleCode !== null) {
            $seen['scale_code'][$scaleCode] = $line;
        }

        $attributes = array_filter([
            'name' => mb_substr($name, 0, 255),
            'barcode' => $barcode,
            'cost' => $cost,
            'quantity' => $quantity,
            'min_stock' => $minStock === null ? null : (int) round($minStock),
            'unit_type' => $unit,
            'scale_code' => $scaleCode,
            'tracks_expiry' => $tracksExpiry,
            'category_id' => $categoryId,
            'ncm' => $ncm,
            'cest' => $cest,
            'cfop' => $cfop,
            'tax_code' => $taxCode,
            'origin' => $origin === null ? null : (int) $origin,
        ], fn ($value) => $value !== null);

        if ($price !== null) {
            $attributes += ['amount' => $price, 'discounts' => 0, 'total_amount' => $price];
        }

        if ($product) {
            $product->fill($attributes)->save();
            $result['updated']++;

            return;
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

    /**
     * Pelo código de barras; sem achar, pelo nome — mas só um produto que
     * ainda não tem código, para o código novo não roubar outro cadastro.
     */
    private function findProduct(Company $company, ?string $barcode, string $name): ?Product
    {
        if ($barcode !== null && $product = Product::findByBarcode($company->id, $barcode)) {
            return $product;
        }

        return Product::where('company_id', $company->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($barcode !== null, fn ($q) => $q->whereNull('barcode'))
            ->first();
    }

    /** Planilha modelo em .xlsx, com exemplos de produto por unidade, por quilo e perecível. */
    public static function templateXlsx(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'modelo').'.xlsx';
        $writer = new XlsxWriter;
        $writer->getOptions()->setColumnWidth(30, 1);
        $writer->getOptions()->setColumnWidthForRange(16, 2, count(self::TEMPLATE_HEADERS));
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues(self::TEMPLATE_HEADERS, (new Style)->setFontBold()));
        // Códigos como texto: assim o Excel não os mostra em notação científica.
        $writer->addRow(Row::fromValues(['Arroz Tipo 1 5kg', '7891234567895', 27.90, 21.50, 40, 10, 'un', '', 'não', 'Mercearia', '10063021', '', '5102', '102', 0]));
        $writer->addRow(Row::fromValues(['Banana Prata', '', 6.99, 3.80, 12.5, 5, 'kg', 12, 'não', 'Hortifruti', '08039000', '', '', '', 0]));
        $writer->addRow(Row::fromValues(['Iogurte Natural 170g', '7891000100103', 3.49, 2.10, 24, 6, 'un', '', 'sim', 'Laticínios', '04039000', '', '', '', 0]));
        $writer->close();

        $content = (string) file_get_contents($path);
        @unlink($path);

        return $content;
    }

    /**
     * "1.234,56" → 1234.56 · "12,5" → 12.5 · "12.50" → 12.5 · "R$ 3,99" → 3.99
     */
    public static function parseNumber(mixed $value, int $decimals = 2): ?float
    {
        if ($value === null || is_bool($value)) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return round((float) $value, $decimals);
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

        return is_numeric($value) ? round((float) $value, $decimals) : null;
    }

    private function parseUnit(mixed $value): ?string
    {
        $word = $this->key((string) $this->text($value));

        return match (true) {
            in_array($word, self::KG_WORDS, true) => Product::KG,
            in_array($word, self::UNIT_WORDS, true) => Product::UNIT,
            default => null,
        };
    }

    private function parseBool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match ($this->key((string) $this->text($value))) {
            'sim', 's', 'yes', 'y', '1', 'x', 'true', 'verdadeiro' => true,
            'nao', 'n', 'no', '0', 'false', 'falso' => false,
            default => null,
        };
    }

    /** Valor de célula como texto: número inteiro sem ".0", data em d/m/Y. */
    private function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof DateTimeInterface => $value->format('d/m/Y'),
            is_float($value) && fmod($value, 1.0) === 0.0 => sprintf('%.0f', $value),
            is_bool($value) => $value ? 'sim' : 'não',
            default => (string) $value,
        };
    }

    private function digits(mixed $value): string
    {
        return preg_replace('/\D/', '', (string) $this->text($value));
    }

    private function key(string $value): string
    {
        return Str::of($value)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();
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
            $key = $this->key((string) $this->text($column));

            foreach (self::COLUMN_ALIASES as $field => $aliases) {
                if (! isset($map[$field]) && in_array($key, $aliases, true)) {
                    $map[$field] = $index;
                }
            }
        }

        return $map;
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function readRows(string $path): array
    {
        $head = (string) file_get_contents($path, false, null, 0, 8);

        if (str_starts_with($head, "PK\x03\x04")) {
            return $this->readXlsx($path);
        }

        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
            throw new ImportFileException('Este é um arquivo .xls antigo. No Excel, use Arquivo › Salvar como › Pasta de Trabalho do Excel (.xlsx) e envie de novo.');
        }

        return $this->readCsv($path);
    }

    private function readXlsx(string $path): array
    {
        $reader = new XlsxReader;

        try {
            $reader->open($path);
        } catch (Throwable) {
            throw new ImportFileException('Não consegui abrir a planilha. Confira se o arquivo é .xlsx ou CSV.');
        }

        $rows = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();

                    if (count($rows) > self::MAX_ROWS + 1) {
                        break;
                    }
                }

                break; // só a primeira aba
            }
        } finally {
            $reader->close();
        }

        return $rows;
    }

    private function readCsv(string $path): array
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
