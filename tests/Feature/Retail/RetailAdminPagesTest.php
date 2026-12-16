<?php

namespace Tests\Feature\Retail;

use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Pages\RetailModuleSettings;
use App\Filament\Admin\Resources\CashRegisterSessionResource;
use App\Filament\Admin\Resources\ProductResource;
use App\Filament\Admin\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Admin\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Admin\Resources\TableResource;
use App\Models\CashRegisterSession;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use App\Services\Retail\ProductSheetImporter;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RetailAdminPagesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->user->companies()->attach($this->company->id);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    #[Test]
    public function the_pos_and_registers_pages_render_for_retail_stores(): void
    {
        CashRegisterSession::create(['company_id' => $this->company->id, 'user_id' => $this->user->id, 'status' => 'closed', 'opening_amount' => 50, 'totals_by_payment_method' => ['cash' => 10], 'difference_amount' => 0]);

        $this->get(PointOfSale::getUrl())->assertOk()->assertSee('posApp', false);
        $this->get(CashRegisterSessionResource::getUrl('index'))->assertOk();
        $this->get(RetailModuleSettings::getUrl())->assertOk();
    }

    #[Test]
    public function the_pos_is_hidden_for_stores_without_the_module(): void
    {
        $this->company->update(['retail_enabled' => false]);

        $this->get(PointOfSale::getUrl())->assertForbidden();
        $this->get(CashRegisterSessionResource::getUrl('index'))->assertForbidden();
    }

    #[Test]
    public function the_restaurant_tables_can_be_hidden_from_the_menu(): void
    {
        $this->assertFalse(TableResource::shouldRegisterNavigation());

        $this->company->update(['retail_settings' => ['hide_restaurant_modules' => false]]);
        $this->assertTrue(TableResource::shouldRegisterNavigation());
    }

    #[Test]
    public function the_settings_page_saves_the_module_parameters(): void
    {
        Livewire::test(RetailModuleSettings::class)
            ->set('data.retail_enabled', true)
            ->set('data.allow_favored', false)
            ->set('data.max_discount_percent', 5)
            ->set('data.receipt_footer', 'Volte sempre!')
            ->call('save')
            ->assertHasNoErrors();

        $settings = $this->company->fresh()->retailSettings();
        $this->assertFalse($settings->bool('allow_favored'));
        $this->assertSame(5.0, $settings->maxDiscountPercent());
        $this->assertSame('Volte sempre!', $settings->get('receipt_footer'));
    }

    #[Test]
    public function the_product_form_validates_and_saves_the_barcode(): void
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);
        $make = function (string $name) use ($category): Product {
            $product = new Product([
                'name' => $name,
                'description' => 'Caixinha 1L',
                'amount' => 4.99,
                'discounts' => 0,
                'total_amount' => 4.99,
                'quantity' => 10,
                'category_id' => $category->id,
            ]);
            $product->company_id = $this->company->id;
            $product->save();

            return $product;
        };

        $milk = $make('Leite Integral');
        $other = $make('Leite Desnatado');

        Livewire::test(EditProduct::class, ['record' => $milk->getRouteKey()])
            ->fillForm(['barcode' => '7891000100104'])
            ->call('save')
            ->assertHasFormErrors(['barcode']);

        Livewire::test(EditProduct::class, ['record' => $milk->getRouteKey()])
            ->fillForm(['barcode' => '7891000100103'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($milk->id, Product::findByBarcode($this->company->id, '7891000100103')?->id);

        Livewire::test(EditProduct::class, ['record' => $other->getRouteKey()])
            ->fillForm(['barcode' => '7891000100103'])
            ->call('save')
            ->assertHasFormErrors(['barcode' => 'unique']);
    }

    #[Test]
    public function products_can_be_imported_from_the_list_page(): void
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);
        $file = UploadedFile::fake()->createWithContent('produtos.csv', "nome;codigo_barras;preco_venda;estoque\nCafé 500g;7891000315507;18,90;12\n");

        Livewire::test(ListProducts::class)
            ->callAction('import_csv', data: ['file' => $file, 'category_id' => $category->id])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('products', ['company_id' => $this->company->id, 'barcode' => '7891000315507', 'name' => 'Café 500g', 'quantity' => 12]);
    }

    #[Test]
    public function the_xlsx_template_can_be_checked_and_then_imported_from_the_list_page(): void
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);
        $upload = fn () => UploadedFile::fake()->createWithContent('modelo-produtos.xlsx', ProductSheetImporter::templateXlsx());

        Livewire::test(ListProducts::class)
            ->callAction('import_csv', data: ['file' => $upload(), 'category_id' => $category->id, 'dry_run' => true])
            ->assertHasNoActionErrors()
            ->assertNotified('Conferência: nada foi gravado');

        $this->assertSame(0, Product::where('company_id', $this->company->id)->count());

        Livewire::test(ListProducts::class)
            ->callAction('import_csv', data: ['file' => $upload(), 'category_id' => $category->id])
            ->assertHasNoActionErrors()
            ->assertNotified('Importação concluída');

        $this->assertSame(3, Product::where('company_id', $this->company->id)->count());
        $this->assertSame(12.5, Product::where('company_id', $this->company->id)->where('name', 'Banana Prata')->sole()->quantity);
    }

    #[Test]
    public function the_product_list_and_csv_template_are_available(): void
    {
        $this->get(ProductResource::getUrl('index'))->assertOk()->assertSee('Importar planilha');
        $this->get(route('admin.products.import-template'))->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
}
