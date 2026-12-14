<?php

namespace Tests\Feature\Retail;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Services\Retail\ProductCsvImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductCsvImportTest extends TestCase
{
    use RefreshDatabase;

    private function importCsv(Company $company, string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $content);
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);

        return app(ProductCsvImporter::class)->import($company, $path, $category->id);
    }

    #[Test]
    public function it_imports_the_template_with_brazilian_numbers(): void
    {
        $company = Company::factory()->create();

        $result = $this->importCsv($company, ProductCsvImporter::templateCsv());

        $this->assertSame(2, $result['created']);
        $this->assertSame([], $result['errors']);

        $rice = Product::where('company_id', $company->id)->where('barcode', '7891234567895')->firstOrFail();
        $this->assertSame('Arroz Tipo 1 5kg', $rice->name);
        $this->assertEquals(27.90, (float) $rice->total_amount);
        $this->assertEquals(21.50, (float) $rice->cost);
        $this->assertSame(40, (int) $rice->quantity);
    }

    #[Test]
    public function it_updates_existing_products_and_reports_bad_lines(): void
    {
        $company = Company::factory()->create();
        $this->importCsv($company, "nome;codigo_barras;preco_venda\nLeite;7891000100103;4,99\n");

        $csv = "Produto,EAN,Preço,Estoque\n"
            ."Leite Integral,7891000100103,5.49,30\n"
            .",7891000315507,3.00,1\n"
            ."Biscoito,7891000100104,2.00,1\n"
            ."Pão de queijo,,abc,1\n";

        $result = $this->importCsv($company, $csv);

        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['created']);
        $this->assertSame(3, $result['skipped']);
        $this->assertCount(3, $result['errors']);

        $milk = Product::findByBarcode($company->id, '7891000100103');
        $this->assertSame('Leite Integral', $milk->name);
        $this->assertEquals(5.49, (float) $milk->total_amount);
        $this->assertSame(30, (int) $milk->quantity);
    }

    #[Test]
    public function the_same_barcode_can_exist_in_two_companies(): void
    {
        $a = Company::factory()->create();
        $b = Company::factory()->create();
        $csv = "nome;codigo_barras;preco_venda\nLeite;7891000100103;4,99\n";

        $this->importCsv($a, $csv);
        $result = $this->importCsv($b, $csv);

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, Product::where('barcode', '7891000100103')->count());
    }

    #[Test]
    public function it_reads_windows_1252_files_from_excel(): void
    {
        $company = Company::factory()->create();
        $csv = mb_convert_encoding("nome;preco_venda\nFeijão;8,49\n", 'Windows-1252', 'UTF-8');

        $this->importCsv($company, $csv);

        $this->assertDatabaseHas('products', ['company_id' => $company->id, 'name' => 'Feijão']);
    }
}
