<?php

namespace Tests\Feature\Stock;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use App\Models\Supplier;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Stock\NfeXmlParser;
use App\Services\Stock\PurchaseInvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PurchaseInvoiceImportTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private int $categoryId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->company = Company::factory()->create();
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);
        $this->categoryId = ProductsCategories::firstOrCreate(['name' => 'Mercearia'])->id;
    }

    private function xml(array $replace = []): string
    {
        return strtr(file_get_contents(base_path('tests/Fixtures/nfe/entrada.xml')), $replace);
    }

    private function product(array $attributes, ?Company $company = null): Product
    {
        $product = new Product(array_merge([
            'description' => '', 'amount' => 10, 'discounts' => 0, 'total_amount' => 10,
            'quantity' => 0, 'category_id' => $this->categoryId, 'active' => true,
        ], $attributes));
        $product->company_id = ($company ?? $this->company)->id;
        $product->save();

        return $product;
    }

    private function service(): PurchaseInvoiceService
    {
        return app(PurchaseInvoiceService::class);
    }

    #[Test]
    public function the_parser_reads_items_costs_and_box_sizes(): void
    {
        $data = app(NfeXmlParser::class)->parse($this->xml());

        $this->assertSame('33261212345678000195550010000123451123456780', $data['access_key']);
        $this->assertSame('12345', $data['number']);
        $this->assertSame('12345678000195', $data['issuer_document']);
        $this->assertSame('Distribuidora Lagos', $data['issuer_name']);
        $this->assertCount(3, $data['items']);

        [$milk, $beans, $coffee] = $data['items'];
        $this->assertSame(306.0, $milk['total_cost']); // 300 − 6 de desconto + 12 de ST
        $this->assertSame('7891000100103', $milk['ean_unit']);
        $this->assertNull($beans['ean']); // "SEM GTIN"
        $this->assertSame(65.0, $beans['total_cost']); // 62 + 3 de frete
        $this->assertSame(94.5, $coffee['total_cost']); // 90 + 4,50 de IPI
    }

    #[Test]
    public function the_parser_rejects_files_that_are_not_an_nfe(): void
    {
        foreach ([
            'isto não é xml',
            '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>',
            $this->xml(['<mod>55</mod>' => '<mod>65</mod>']),
        ] as $content) {
            try {
                app(NfeXmlParser::class)->parse($content);
                $this->fail('Deveria recusar o arquivo.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('xml', $e->errors());
            }
        }
    }

    #[Test]
    public function importing_creates_the_supplier_and_matches_products_by_ean(): void
    {
        $milk = $this->product(['name' => 'Leite Integral 1L', 'barcode' => '7891000100103']);
        $coffee = $this->product(['name' => 'Café 500g', 'barcode' => '5901234123457']);
        // Mesmo EAN em outra loja não pode ser vinculado
        $this->product(['name' => 'Outro', 'barcode' => '7891000100103'], Company::factory()->create());

        $invoice = $this->service()->import($this->company, $this->user, $this->xml());

        $this->assertSame(PurchaseInvoice::STATUS_DRAFT, $invoice->status);
        $this->assertDatabaseHas('suppliers', ['company_id' => $this->company->id, 'document_number' => '12345678000195', 'name' => 'Distribuidora Lagos']);
        Storage::disk('local')->assertExists($invoice->xml_path);

        [$i1, $i2, $i3] = $invoice->items->values()->all();
        $this->assertSame([$milk->id, PurchaseInvoiceItem::ACTION_LINK, 6, 'ean_unit'], [$i1->product_id, $i1->action, $i1->units_per_package, $i1->match_source]);
        $this->assertSame([null, PurchaseInvoiceItem::ACTION_CREATE, 1], [$i2->product_id, $i2->action, $i2->units_per_package]);
        $this->assertSame([$coffee->id, 'ean'], [$i3->product_id, $i3->match_source]);
        $this->assertSame(12, $i1->stockUnits());
        $this->assertSame(25.5, $i1->unitCost());
    }

    #[Test]
    public function confirming_adds_stock_updates_cost_and_creates_new_products(): void
    {
        $milk = $this->product(['name' => 'Leite Integral 1L', 'barcode' => '7891000100103', 'quantity' => 3, 'cost' => 4]);
        $coffee = $this->product(['name' => 'Café 500g', 'barcode' => '5901234123457', 'quantity' => 2, 'cost' => 14]);
        $invoice = $this->service()->import($this->company, $this->user, $this->xml());
        $invoice->items()->where('item_number', 2)->update(['sale_price' => 8.49]);
        $supplierId = $invoice->supplier_id;
        $order = SupplierOrder::create([
            'company_id' => $this->company->id, 'supplier_id' => $supplierId, 'product_id' => $coffee->id,
            'quantity_suggested' => 6, 'quantity_ordered' => 6, 'requested_at' => now(), 'status' => SupplierOrder::STATUS_PENDING,
        ]);

        $this->service()->confirm($invoice, PurchaseInvoice::COST_AVERAGE, $this->categoryId);

        $milk->refresh();
        $this->assertSame(15, (int) $milk->quantity); // 3 + 2 caixas × 6
        $this->assertEqualsWithDelta((3 * 4 + 12 * 25.5) / 15, (float) $milk->cost, 0.01); // custo médio

        $coffee->refresh();
        $this->assertSame(8, (int) $coffee->quantity); // pedido recebido não soma de novo
        $this->assertEqualsWithDelta((2 * 14 + 6 * 15.75) / 8, (float) $coffee->cost, 0.01);

        $beans = Product::where('company_id', $this->company->id)->where('name', 'FEIJAO CARIOCA TIPO 1 1KG')->firstOrFail();
        $this->assertSame(10, (int) $beans->quantity);
        $this->assertEquals(6.5, (float) $beans->cost);
        $this->assertEquals(8.49, (float) $beans->total_amount);
        $this->assertSame($supplierId, $beans->supplier_id);

        $this->assertSame(SupplierOrder::STATUS_RECEIVED, $order->fresh()->status);
        $this->assertTrue($invoice->fresh()->isConfirmed());
    }

    #[Test]
    public function the_last_cost_method_replaces_the_cost(): void
    {
        $milk = $this->product(['name' => 'Leite', 'barcode' => '7891000100103', 'quantity' => 3, 'cost' => 4]);
        $invoice = $this->service()->import($this->company, $this->user, $this->xml());
        $invoice->items()->where('item_number', '!=', 1)->update(['action' => PurchaseInvoiceItem::ACTION_IGNORE]);

        $this->service()->confirm($invoice, PurchaseInvoice::COST_LAST);

        $this->assertEquals(25.5, (float) $milk->fresh()->cost);
        $this->assertSame(1, Product::where('company_id', $this->company->id)->count()); // ignorados não criam produto
    }

    #[Test]
    public function the_same_invoice_cannot_enter_stock_twice(): void
    {
        $invoice = $this->service()->import($this->company, $this->user, $this->xml());
        $again = $this->service()->import($this->company, $this->user, $this->xml());
        $this->assertSame($invoice->id, $again->id); // rascunho reaberto, não duplicado

        $invoice->items()->update(['action' => PurchaseInvoiceItem::ACTION_IGNORE]);
        $invoice->items()->where('item_number', 2)->update(['action' => PurchaseInvoiceItem::ACTION_CREATE, 'sale_price' => 9]);
        $this->service()->confirm($invoice, PurchaseInvoice::COST_LAST, $this->categoryId);

        $this->expectException(ValidationException::class);
        $this->service()->import($this->company, $this->user, $this->xml());
    }

    #[Test]
    public function confirming_reports_items_that_need_attention(): void
    {
        $invoice = $this->service()->import($this->company, $this->user, $this->xml());

        try {
            $this->service()->confirm($invoice, PurchaseInvoice::COST_LAST, null);
            $this->fail('Deveria pedir preço e categoria dos produtos novos.');
        } catch (ValidationException $e) {
            $messages = implode(' ', $e->errors()['items']);
            $this->assertStringContainsString('preço de venda', $messages);
            $this->assertStringContainsString('categoria', $messages);
        }

        $this->assertSame(0, Product::count());
        $this->assertFalse($invoice->fresh()->isConfirmed());
    }

    #[Test]
    public function the_next_invoice_remembers_links_made_by_hand(): void
    {
        $beans = $this->product(['name' => 'Feijão Carioca 1kg']);
        $invoice = $this->service()->import($this->company, $this->user, $this->xml());
        $invoice->items()->update(['action' => PurchaseInvoiceItem::ACTION_IGNORE]);
        $invoice->items()->where('item_number', 2)->update(['action' => PurchaseInvoiceItem::ACTION_LINK, 'product_id' => $beans->id, 'units_per_package' => 1]);
        $this->service()->confirm($invoice);

        $next = $this->service()->import($this->company, $this->user, $this->xml([
            '33261212345678000195550010000123451123456780' => '33261212345678000195550010000123461123456781',
            '<nNF>12345</nNF>' => '<nNF>12346</nNF>',
        ]));

        $item = $next->items->firstWhere('item_number', 2);
        $this->assertSame([$beans->id, 'memory'], [$item->product_id, $item->match_source]);
        $this->assertSame(1, Supplier::where('company_id', $this->company->id)->count());
    }

    #[Test]
    public function linking_to_a_product_from_another_company_is_refused(): void
    {
        $foreign = $this->product(['name' => 'Outro'], Company::factory()->create());
        $invoice = $this->service()->import($this->company, $this->user, $this->xml());
        $invoice->items()->update(['action' => PurchaseInvoiceItem::ACTION_IGNORE]);
        $invoice->items()->where('item_number', 2)->update(['action' => PurchaseInvoiceItem::ACTION_LINK, 'product_id' => $foreign->id]);

        $this->expectException(ValidationException::class);
        $this->service()->confirm($invoice);
    }
}
