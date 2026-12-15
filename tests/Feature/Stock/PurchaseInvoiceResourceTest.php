<?php

namespace Tests\Feature\Stock;

use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages\EditPurchaseInvoice;
use App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages\ListPurchaseInvoices;
use App\Filament\Admin\Resources\SupplierResource\Pages\ManageSuppliers;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PurchaseInvoiceResourceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->company = Company::factory()->create();
        $user = User::factory()->create();
        $user->companies()->attach($this->company->id);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    private function upload(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('nfe.xml', file_get_contents(base_path('tests/Fixtures/nfe/entrada.xml')));
    }

    #[Test]
    public function the_list_page_renders(): void
    {
        $this->get(PurchaseInvoiceResource::getUrl('index'))->assertOk()->assertSee('Ler código de barras da nota')->assertSee('Enviar XML');
    }

    #[Test]
    public function an_xml_can_be_imported_reviewed_and_confirmed_from_the_panel(): void
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);
        $milk = new Product(['name' => 'Leite', 'barcode' => '7891000100103', 'description' => '', 'amount' => 5, 'discounts' => 0, 'total_amount' => 5, 'quantity' => 0, 'category_id' => $category->id, 'active' => true]);
        $milk->company_id = $this->company->id;
        $milk->save();

        Livewire::test(ListPurchaseInvoices::class)
            ->callAction('import_xml', data: ['file' => $this->upload()])
            ->assertHasNoActionErrors();

        $invoice = PurchaseInvoice::where('company_id', $this->company->id)->firstOrFail();
        $items = $invoice->items->keyBy('item_number');

        $page = Livewire::test(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertOk()
            ->assertSee('FEIJAO CARIOCA TIPO 1 1KG');

        // Sem preço do produto novo: não dá entrada
        Livewire::test(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
            ->callAction('confirm')
            ->assertHasErrors();
        $this->assertFalse($invoice->fresh()->isConfirmed());

        $page->set("data.items.record-{$items[2]->id}.sale_price", '8.49')
            ->set("data.items.record-{$items[3]->id}.action", 'ignore')
            ->set('data.new_products_category_id', $category->id)
            ->set('data.cost_method', PurchaseInvoice::COST_LAST)
            ->callAction('confirm')
            ->assertHasNoActionErrors();

        $this->assertTrue($invoice->fresh()->isConfirmed());
        $this->assertSame(12, (int) $milk->fresh()->quantity);
        $this->assertDatabaseHas('products', ['company_id' => $this->company->id, 'name' => 'FEIJAO CARIOCA TIPO 1 1KG', 'quantity' => 10]);
        $this->assertDatabaseMissing('products', ['company_id' => $this->company->id, 'name' => 'CAFE TORRADO MOIDO 500G']);

        // Nota confirmada fica só para consulta
        Livewire::test(EditPurchaseInvoice::class, ['record' => $invoice->getRouteKey()])
            ->assertOk()
            ->assertDontSee('Dar entrada no estoque')
            ->assertSee('Entrada feita em');
    }

    #[Test]
    public function other_companies_invoices_are_not_listed(): void
    {
        $other = Company::factory()->create();
        PurchaseInvoice::create([
            'company_id' => $other->id, 'access_key' => str_repeat('1', 44), 'number' => '999',
            'issuer_document' => '12345678000195', 'issuer_name' => 'Fornecedor de outra loja',
        ]);

        Livewire::test(ListPurchaseInvoices::class)->assertDontSee('Fornecedor de outra loja');
    }

    #[Test]
    public function supplier_cnpj_is_stored_as_digits_and_must_be_unique(): void
    {
        Livewire::test(ManageSuppliers::class)
            ->callAction('create', data: ['name' => 'Distribuidora', 'document_number' => '12.345.678/0001-95'])
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('suppliers', ['company_id' => $this->company->id, 'document_number' => '12345678000195']);

        Livewire::test(ManageSuppliers::class)
            ->callAction('create', data: ['name' => 'Outra', 'document_number' => '12.345.678/0001-95'])
            ->assertHasActionErrors(['document_number']);

        $this->assertSame(1, Supplier::count());
    }
}
