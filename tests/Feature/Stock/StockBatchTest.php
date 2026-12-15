<?php

namespace Tests\Feature\Stock;

use App\Filament\Admin\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Admin\Resources\ProductResource\RelationManagers\BatchesRelationManager;
use App\Filament\Admin\Resources\StockBatchResource\Pages\ListStockBatches;
use App\Models\Company;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\PurchaseInvoice;
use App\Models\StockBatch;
use App\Models\StockBatchMovement;
use App\Models\StockLoss;
use App\Models\User;
use App\Services\Stock\PurchaseInvoiceService;
use App\Services\Stock\StockBatchService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StockBatchTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private StockBatchService $batches;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);
        $this->batches = app(StockBatchService::class);
    }

    private function product(array $overrides = [], ?Company $company = null): Product
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Laticínios']);

        return Product::forceCreate(array_merge([
            'company_id' => ($company ?? $this->company)->id,
            'category_id' => $category->id,
            'name' => 'Iogurte',
            'description' => '',
            'amount' => 5,
            'discounts' => 0,
            'total_amount' => 5,
            'cost' => 3,
            'quantity' => 10,
            'tracks_expiry' => true,
            'active' => true,
        ], $overrides));
    }

    /** Iogurte com 10 no estoque: 4 vencem em 10 dias, 4 em 3 dias, 2 sem lote. */
    private function yogurt(): array
    {
        $product = $this->product();
        $late = $this->batches->receive($product, 4, today()->addDays(10), 'L-TARDE');
        $soon = $this->batches->receive($product, 4, today()->addDays(3), 'L-CEDO');

        return [$product, $soon, $late];
    }

    private function url(string $name, array $extra = []): string
    {
        return route('admin.pos.'.$name, array_merge(['company' => $this->company->uuid], $extra));
    }

    private function sell(Product $product, float $quantity)
    {
        $this->actingAs($this->user)->postJson($this->url('register.open'), ['opening_amount' => 0]);

        return $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => $quantity]],
            'payments' => [['method' => 'pix']],
        ])->assertCreated();
    }

    private function panel(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    #[Test]
    public function sale_takes_from_the_batch_that_expires_first_and_cancel_gives_it_back(): void
    {
        [$product, $soon, $late] = $this->yogurt();

        $number = $this->sell($product, 5)->json('data.order.number');

        $this->assertSame(0, $soon->fresh()->quantity);
        $this->assertSame(3, $late->fresh()->quantity);
        $this->assertSame(5, $product->fresh()->quantity);
        $this->assertSame(2, StockBatchMovement::count());

        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $number, 'reason' => 'Cliente desistiu'])->assertOk();

        $this->assertSame(4, $soon->fresh()->quantity);
        $this->assertSame(4, $late->fresh()->quantity);
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(0, StockBatchMovement::count());
    }

    #[Test]
    public function stock_without_batch_never_blocks_the_sale(): void
    {
        [$product, $soon, $late] = $this->yogurt();

        $this->sell($product, 9);

        $this->assertSame(0, $soon->fresh()->quantity);
        $this->assertSame(0, $late->fresh()->quantity);
        $this->assertSame(1, $product->fresh()->quantity);
    }

    #[Test]
    public function products_without_expiry_control_are_untouched(): void
    {
        $product = $this->product(['tracks_expiry' => false]);

        $this->sell($product, 2);

        $this->assertSame(0, StockBatchMovement::count());
        $this->assertSame(8, $product->fresh()->quantity);
    }

    #[Test]
    public function marketplace_order_shipping_also_uses_fefo(): void
    {
        [$product, $soon] = $this->yogurt();
        $order = Order::forceCreate([
            'uuid' => (string) Str::uuid(), 'company_id' => $this->company->id, 'status' => Order::STATUS_PROCESSING,
            'subtotal' => 15, 'discount_amount' => 0, 'fee_amount' => 0, 'total_amount' => 15, 'payment_method' => 'pix', 'channel' => 'online',
        ]);
        $order->items()->create(['uuid' => (string) Str::uuid(), 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 3, 'unit_price' => 5, 'total_amount' => 15]);

        $order->ship();

        $this->assertSame(1, $soon->fresh()->quantity);
    }

    #[Test]
    public function expired_batch_loss_lowers_batch_and_stock_and_can_be_undone(): void
    {
        $product = $this->product();
        $expired = $this->batches->receive($product, 3, today()->subDays(2), 'VENCIDO');
        $this->batches->receive($product, 5, today()->addDays(20));

        $loss = $this->batches->registerLoss($expired);

        $this->assertSame('vencido', $loss->reason);
        $this->assertSame($expired->id, $loss->stock_batch_id);
        $this->assertSame(0, $expired->fresh()->quantity);
        $this->assertSame(7, $product->fresh()->quantity);

        $loss->delete();

        $this->assertSame(3, $expired->fresh()->quantity);
        $this->assertSame(10, $product->fresh()->quantity);
    }

    #[Test]
    public function loss_without_batch_takes_from_the_first_to_expire(): void
    {
        [$product, $soon, $late] = $this->yogurt();

        StockLoss::create(['company_id' => $this->company->id, 'product_id' => $product->id, 'quantity' => 2, 'reason' => 'quebrado']);

        $this->assertSame(2, $soon->fresh()->quantity);
        $this->assertSame(4, $late->fresh()->quantity);
    }

    #[Test]
    public function expiring_lists_expired_and_soon_only_with_balance(): void
    {
        $product = $this->product();
        $expired = $this->batches->receive($product, 1, today()->subDay());
        $soon = $this->batches->receive($product, 1, today()->addDays(5));
        $this->batches->receive($product, 1, today()->addDays(30));
        $this->batches->receive($product, 1, today()->addDays(2))->update(['quantity' => 0]);
        $this->batches->receive($this->product([], Company::factory()->create()), 1, today());

        $this->assertSame([$expired->id, $soon->id], $this->batches->expiring($this->company, 7)->pluck('id')->all());
    }

    #[Test]
    public function purchase_invoice_creates_batches_with_the_expiry_from_the_xml_or_the_conference(): void
    {
        $xml = file_get_contents(base_path('tests/Fixtures/nfe/entrada.xml'));
        // O fornecedor informou lote e validade do leite (grupo <rastro>).
        $xml = preg_replace('/(<xProd>LEITE INTEGRAL 1L CX 6<\/xProd>.*?)(<\/prod>)/s', '$1<rastro><nLote>L2612</nLote><qLote>24</qLote><dFab>2026-12-01</dFab><dVal>2027-03-15</dVal></rastro>$2', $xml, 1);

        $service = app(PurchaseInvoiceService::class);
        $invoice = $service->import($this->company, $this->user, $xml);
        $milk = $invoice->items->firstWhere('description', 'LEITE INTEGRAL 1L CX 6');
        $this->assertSame('L2612', $milk->batch_code);
        $this->assertSame('2027-03-15', $milk->expires_at->toDateString());

        // Na conferência, o operador informa a validade do café.
        $invoice->items->firstWhere('description', 'CAFE TORRADO MOIDO 500G')->update(['expires_at' => '2027-06-30']);
        $invoice->items()->update(['sale_price' => 9.99]);

        $service->confirm($invoice->fresh(), PurchaseInvoice::COST_LAST, ProductsCategories::firstOrCreate(['name' => 'Mercearia'])->id);

        $batches = StockBatch::with('product')->get()->keyBy(fn ($b) => $b->product->name);
        $this->assertCount(2, $batches);
        $milkBatch = $batches->first(fn ($b) => $b->batch_code === 'L2612');
        $this->assertSame('2027-03-15', $milkBatch->expires_at->toDateString());
        $this->assertSame((float) $milkBatch->product->quantity, (float) $milkBatch->quantity);
        $this->assertTrue($milkBatch->product->tracks_expiry);
        $this->assertTrue($batches->contains(fn ($b) => $b->expires_at->toDateString() === '2027-06-30'));
    }

    #[Test]
    public function pdv_warns_when_the_next_batch_is_expired(): void
    {
        $product = $this->product(['barcode' => '7891000100103']);
        $this->batches->receive($product, 2, today()->subDay());

        $this->actingAs($this->user)->getJson($this->url('products', ['q' => '7891000100103']))
            ->assertOk()
            ->assertJsonPath('data.0.expired_batch', today()->subDay()->format('d/m/Y'));
    }

    #[Test]
    public function batch_entry_from_the_product_page(): void
    {
        $product = $this->product(['quantity' => 3]);
        $this->panel();

        // Informar a validade do que já está no estoque (sem somar).
        Livewire::test(BatchesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callTableAction('add_batch', data: ['quantity' => 3, 'expires_at' => today()->addDays(15)->toDateString(), 'batch_code' => 'A1', 'add_to_stock' => false]);

        $this->assertSame(3, $product->fresh()->quantity);
        $this->assertSame(3, StockBatch::firstOrFail()->quantity);

        // Mais do que o estoque sem lote, sem somar: recusado.
        Livewire::test(BatchesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callTableAction('add_batch', data: ['quantity' => 1, 'expires_at' => today()->addDays(15)->toDateString(), 'add_to_stock' => false]);
        $this->assertSame(1, StockBatch::count());

        // Mercadoria nova: soma ao estoque.
        Livewire::test(BatchesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
            ->callTableAction('add_batch', data: ['quantity' => 6, 'expires_at' => today()->addDays(30)->toDateString(), 'add_to_stock' => true]);
        $this->assertSame(9, $product->fresh()->quantity);
    }

    #[Test]
    public function validity_list_is_per_store_and_registers_the_loss(): void
    {
        $product = $this->product();
        $expired = $this->batches->receive($product, 2, today()->subDay());
        $foreign = $this->batches->receive($this->product([], Company::factory()->create()), 1, today()->subDay());
        $this->panel();

        Livewire::test(ListStockBatches::class)
            ->assertCanSeeTableRecords([$expired])
            ->assertCanNotSeeTableRecords([$foreign])
            ->callTableAction('loss', $expired, data: ['quantity' => 2]);

        $this->assertSame(0, $expired->fresh()->quantity);
        $this->assertSame('vencido', StockLoss::firstOrFail()->reason);
    }
}
