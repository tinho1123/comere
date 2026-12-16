<?php

namespace Tests\Feature\Retail;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Services\Retail\ProductSheetImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductSheetImportTest extends TestCase
{
    use RefreshDatabase;

    private function import(Company $company, string $content, bool $dryRun = false): array
    {
        $path = tempnam(sys_get_temp_dir(), 'planilha');
        file_put_contents($path, $content);
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);

        return app(ProductSheetImporter::class)->import($company, $path, $category->id, $dryRun);
    }

    /** Monta um .xlsx de verdade, com os tipos de célula que o Excel grava. */
    private function xlsx(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($rows as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        return (string) file_get_contents($path);
    }

    #[Test]
    public function it_imports_the_xlsx_template_with_weighed_and_perishable_products(): void
    {
        $company = Company::factory()->create();
        $produce = ProductsCategories::create(['name' => 'Hortifruti']);
        $dairy = ProductsCategories::create(['name' => 'Laticínios']);

        $result = $this->import($company, ProductSheetImporter::templateXlsx());

        $this->assertSame(3, $result['created']);
        $this->assertSame([], $result['errors']);
        $this->assertSame([], $result['notes']);

        $rice = Product::findByBarcode($company->id, '7891234567895');
        $this->assertSame('Arroz Tipo 1 5kg', $rice->name);
        $this->assertEquals(27.90, (float) $rice->total_amount);
        $this->assertEquals(21.50, (float) $rice->cost);
        $this->assertSame(40, $rice->quantity);
        $this->assertSame(Product::UNIT, $rice->unit_type);
        $this->assertSame('10063021', $rice->ncm);
        $this->assertSame('5102', $rice->cfop);
        $this->assertSame('102', $rice->tax_code);

        $banana = Product::where('company_id', $company->id)->where('name', 'Banana Prata')->firstOrFail();
        $this->assertSame(Product::KG, $banana->unit_type);
        $this->assertSame(12.5, $banana->quantity);
        $this->assertSame(12, $banana->scale_code);
        $this->assertSame($produce->id, $banana->category_id);
        $this->assertSame('08039000', $banana->ncm);

        $yogurt = Product::findByBarcode($company->id, '7891000100103');
        $this->assertTrue($yogurt->tracks_expiry);
        $this->assertSame($dairy->id, $yogurt->category_id);
    }

    #[Test]
    public function it_reads_numeric_cells_that_excel_writes_in_xlsx(): void
    {
        $company = Company::factory()->create();

        // Excel guarda o EAN como número e tira o zero da frente do NCM e do CEST.
        $result = $this->import($company, $this->xlsx([
            ['Produto', 'EAN', 'Preço', 'Estoque', 'NCM', 'CEST', 'CST'],
            ['Feijão Carioca 1kg', 7891000100103, 8.49, 60, 7133319, 300100, 0],
        ]));

        $this->assertSame([], $result['errors']);
        $bean = Product::findByBarcode($company->id, '7891000100103');
        $this->assertSame('Feijão Carioca 1kg', $bean->name);
        $this->assertSame('07133319', $bean->ncm);
        $this->assertSame('0300100', $bean->cest);
        $this->assertSame('00', $bean->tax_code);
        $this->assertSame(60, $bean->quantity);
    }

    #[Test]
    public function it_updates_existing_products_and_reports_bad_lines(): void
    {
        $company = Company::factory()->create();
        $this->import($company, "nome;codigo_barras;preco_venda\nLeite;7891000100103;4,99\n");

        $csv = "Produto,EAN,Preço,Estoque\n"
            ."Leite Integral,7891000100103,5.49,30\n"
            .",7891000315507,3.00,1\n"
            ."Biscoito,7891000100104,2.00,1\n"
            ."Pão de queijo,,abc,1\n";

        $result = $this->import($company, $csv);

        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['created']);
        $this->assertSame(3, $result['skipped']);
        $this->assertCount(3, $result['errors']);

        $milk = Product::findByBarcode($company->id, '7891000100103');
        $this->assertSame('Leite Integral', $milk->name);
        $this->assertEquals(5.49, (float) $milk->total_amount);
        $this->assertSame(30, $milk->quantity);
    }

    #[Test]
    public function empty_cells_never_erase_what_is_registered(): void
    {
        $company = Company::factory()->create();
        $this->import($company, "nome;codigo_barras;preco_venda;preco_custo;ncm\nLeite;7891000100103;4,99;3,50;04012010\n");

        // Atualiza só o estoque, pelo nome, com as outras colunas vazias.
        $result = $this->import($company, "nome;codigo_barras;preco_venda;preco_custo;estoque;ncm\nleite;;;;18;\n");

        $this->assertSame(1, $result['updated']);
        $milk = Product::where('company_id', $company->id)->sole();
        $this->assertSame('7891000100103', $milk->barcode);
        $this->assertEquals(4.99, (float) $milk->total_amount);
        $this->assertEquals(3.50, (float) $milk->cost);
        $this->assertSame('04012010', $milk->ncm);
        $this->assertSame(18, $milk->quantity);
    }

    #[Test]
    public function a_new_barcode_is_attached_to_the_product_with_the_same_name(): void
    {
        $company = Company::factory()->create();
        $this->import($company, "nome;preco_venda\nCafé 500g;18,90\n");

        $result = $this->import($company, "nome;codigo_barras;preco_venda\nCafé 500g;7891000315507;19,90\n");

        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['created']);
        $this->assertSame('7891000315507', Product::where('company_id', $company->id)->sole()->barcode);
    }

    #[Test]
    public function it_explains_barcodes_that_excel_turned_into_scientific_notation(): void
    {
        $company = Company::factory()->create();

        $result = $this->import($company, "nome;codigo_barras;preco_venda\nArroz;7,89123E+12;27,90\n");

        $this->assertSame(1, $result['skipped']);
        $this->assertStringContainsString('notação científica', $result['errors'][0]);
        $this->assertSame(0, Product::where('company_id', $company->id)->count());
    }

    #[Test]
    public function fractional_stock_needs_a_product_sold_by_kilo(): void
    {
        $company = Company::factory()->create();

        $result = $this->import($company, "nome;preco_venda;estoque;unidade\nTomate;7,99;3,250;\nCebola;5,49;2,755;kg\n");

        $this->assertSame(1, $result['created']);
        $this->assertStringContainsString('só vale para produto vendido por quilo', $result['errors'][0]);
        $this->assertSame(2.755, Product::where('name', 'Cebola')->sole()->quantity);
    }

    #[Test]
    public function scale_codes_cannot_repeat_in_the_store(): void
    {
        $company = Company::factory()->create();
        $this->import($company, "nome;preco_venda;unidade;codigo_balanca\nBanana;6,99;kg;12\n");

        $result = $this->import($company, "nome;preco_venda;unidade;codigo_balanca\nMaçã;9,99;kg;12\nPera;11,99;kg;30\nUva;14,99;kg;30\n");

        $this->assertSame(1, $result['created']);
        $this->assertStringContainsString('já é do produto "Banana"', $result['errors'][0]);
        $this->assertStringContainsString('repetido no arquivo', $result['errors'][1]);

        // Em outra loja o mesmo código da balança é livre.
        $other = Company::factory()->create();
        $this->assertSame(1, $this->import($other, "nome;preco_venda;unidade;codigo_balanca\nMaçã;9,99;kg;12\n")['created']);
    }

    #[Test]
    public function an_unknown_category_falls_back_with_a_note(): void
    {
        $company = Company::factory()->create();

        $result = $this->import($company, "nome;preco_venda;categoria\nSabão em pó;12,90;Limpeza Pesada\n");

        $this->assertSame(1, $result['created']);
        $this->assertSame([], $result['errors']);
        $this->assertStringContainsString('"Limpeza Pesada" não existe', $result['notes'][0]);
        $this->assertSame('Mercearia', Product::where('company_id', $company->id)->sole()->category->name);
        $this->assertDatabaseMissing('products_categories', ['name' => 'Limpeza Pesada']);
    }

    #[Test]
    public function a_dry_run_checks_everything_and_saves_nothing(): void
    {
        $company = Company::factory()->create();
        $this->import($company, "nome;codigo_barras;preco_venda\nLeite;7891000100103;4,99\n");

        $result = $this->import($company, "nome;codigo_barras;preco_venda\nLeite;7891000100103;5,49\nCafé;7891000315507;18,90\nPão;;abc\n", dryRun: true);

        $this->assertTrue($result['dry_run']);
        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, Product::where('company_id', $company->id)->count());
        $this->assertEquals(4.99, (float) Product::findByBarcode($company->id, '7891000100103')->total_amount);
    }

    #[Test]
    public function it_rejects_old_xls_files_with_a_clear_message(): void
    {
        $company = Company::factory()->create();

        $result = $this->import($company, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 64));

        $this->assertStringContainsString('.xls antigo', $result['errors'][0]);
    }

    #[Test]
    public function the_same_barcode_can_exist_in_two_companies(): void
    {
        $a = Company::factory()->create();
        $b = Company::factory()->create();
        $csv = "nome;codigo_barras;preco_venda\nLeite;7891000100103;4,99\n";

        $this->import($a, $csv);
        $result = $this->import($b, $csv);

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, Product::where('barcode', '7891000100103')->count());
    }

    #[Test]
    public function it_reads_windows_1252_files_from_excel(): void
    {
        $company = Company::factory()->create();
        $csv = mb_convert_encoding("nome;preco_venda\nFeijão;8,49\n", 'Windows-1252', 'UTF-8');

        $this->import($company, $csv);

        $this->assertDatabaseHas('products', ['company_id' => $company->id, 'name' => 'Feijão']);
    }
}
