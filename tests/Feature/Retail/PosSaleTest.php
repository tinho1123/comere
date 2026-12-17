<?php

namespace Tests\Feature\Retail;

use App\Models\CashRegisterSession;
use App\Models\Client;
use App\Models\Company;
use App\Models\FavoredTransaction;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PosSaleTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);
    }

    private function product(array $overrides = [], ?Company $company = null): Product
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);

        return Product::forceCreate(array_merge([
            'company_id' => ($company ?? $this->company)->id,
            'category_id' => $category->id,
            'name' => 'Produto '.uniqid(),
            'description' => '',
            'amount' => 10,
            'discounts' => 0,
            'total_amount' => 10,
            'cost' => 6,
            'quantity' => 20,
            'active' => true,
        ], $overrides));
    }

    private function url(string $name, array $extra = []): string
    {
        return route('admin.pos.'.$name, array_merge(['company' => $this->company->uuid], $extra));
    }

    private function openRegister(float $amount = 50): void
    {
        $this->actingAs($this->user)
            ->postJson($this->url('register.open'), ['opening_amount' => $amount])
            ->assertCreated();
    }

    #[Test]
    public function it_finds_product_by_barcode_only_inside_the_company(): void
    {
        $this->product(['barcode' => '7891000100103', 'name' => 'Leite Integral']);
        $other = Company::factory()->create(['retail_enabled' => true]);
        $this->product(['barcode' => '5901234123457', 'name' => 'Produto de outra loja'], $other);

        $this->actingAs($this->user)->getJson($this->url('products', ['q' => '7891000100103']))
            ->assertOk()
            ->assertJsonPath('exact', true)
            ->assertJsonPath('data.0.name', 'Leite Integral');

        $this->actingAs($this->user)->getJson($this->url('products', ['q' => '5901234123457']))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    #[Test]
    public function it_blocks_companies_without_the_retail_module_and_other_tenants(): void
    {
        $plain = Company::factory()->create(['retail_enabled' => false]);
        $this->user->companies()->attach($plain->id);

        $this->actingAs($this->user)
            ->getJson(route('admin.pos.state', ['company' => $plain->uuid]))
            ->assertForbidden();

        $foreign = Company::factory()->create(['retail_enabled' => true]);

        $this->actingAs($this->user)
            ->getJson(route('admin.pos.state', ['company' => $foreign->uuid]))
            ->assertForbidden();
    }

    #[Test]
    public function it_requires_an_open_register_by_default(): void
    {
        $product = $this->product();

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'pix',
        ])->assertStatus(422)->assertJsonValidationErrors('register');
    }

    #[Test]
    public function a_cash_sale_uses_database_prices_decrements_stock_and_returns_change(): void
    {
        $this->openRegister();
        $rice = $this->product(['total_amount' => 27.90, 'amount' => 27.90, 'quantity' => 10]);
        $beans = $this->product(['total_amount' => 8.49, 'amount' => 8.49, 'quantity' => 5]);

        $response = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [
                ['product' => $rice->uuid, 'quantity' => 1],
                ['product' => $beans->uuid, 'quantity' => 2],
                ['product' => $rice->uuid, 'quantity' => 1],
            ],
            'payment_method' => 'cash',
            'received_amount' => 100,
            'unit_price' => 0.01, // ignorado: preço sempre vem do banco
        ])->assertCreated();

        $total = round(27.90 * 2 + 8.49 * 2, 2);
        $response->assertJsonPath('data.order.total_amount', $total)
            ->assertJsonPath('data.order.change_amount', round(100 - $total, 2));

        $order = Order::where('uuid', $response->json('data.order.uuid'))->firstOrFail();
        $this->assertSame(Order::CHANNEL_PRESENTIAL, $order->channel);
        $this->assertSame(Order::STATUS_DELIVERED, $order->status);
        $this->assertNotNull($order->cash_register_session_id);
        $this->assertCount(2, $order->items);
        $this->assertSame(8, $rice->fresh()->quantity);
        $this->assertSame(3, $beans->fresh()->quantity);
    }

    #[Test]
    public function it_refuses_selling_more_than_the_stock_when_configured(): void
    {
        $this->openRegister();
        $product = $this->product(['quantity' => 1]);

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 2]],
            'payment_method' => 'pix',
        ])->assertStatus(422)->assertJsonValidationErrors('items');

        $this->assertSame(1, $product->fresh()->quantity);
        $this->assertSame(0, Order::count());
    }

    #[Test]
    public function it_refuses_products_from_another_company(): void
    {
        $this->openRegister();
        $foreign = $this->product([], Company::factory()->create());

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $foreign->uuid, 'quantity' => 1]],
            'payment_method' => 'pix',
        ])->assertStatus(422);

        $this->assertSame(20, $foreign->fresh()->quantity);
    }

    #[Test]
    public function it_enforces_the_discount_limit(): void
    {
        $this->openRegister();
        $product = $this->product(['total_amount' => 100, 'amount' => 100]);

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'pix',
            'discount_amount' => 15, // padrão: até 10%
        ])->assertStatus(422)->assertJsonValidationErrors('discount_amount');

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'pix',
            'discount_amount' => 10,
        ])->assertCreated()->assertJsonPath('data.order.total_amount', 90);
    }

    #[Test]
    public function a_favored_sale_creates_debts_that_add_up_to_the_charged_total(): void
    {
        $this->openRegister();
        $client = Client::factory()->create(['name' => 'Dona Maria']);
        $client->companies()->attach($this->company->id, ['is_active' => true]);
        $a = $this->product(['total_amount' => 30, 'amount' => 30]);
        $b = $this->product(['total_amount' => 20, 'amount' => 20, 'favored_price' => 22]);

        $response = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $a->uuid, 'quantity' => 1], ['product' => $b->uuid, 'quantity' => 1]],
            'payment_method' => 'favored',
            'client' => $client->uuid,
            'discount_amount' => 5,
        ])->assertCreated();

        // Fiado usa o preço de fiado quando o produto tem um (22 em vez de 20).
        $response->assertJsonPath('data.order.total_amount', 47);

        $debts = FavoredTransaction::where('client_id', $client->id)->get();
        $this->assertCount(2, $debts);
        $this->assertEqualsWithDelta(47, $debts->sum('favored_total'), 0.02);
        $this->assertSame('Dona Maria', $debts->first()->client_name);
    }

    #[Test]
    public function a_favored_sale_needs_a_client(): void
    {
        $this->openRegister();
        $product = $this->product();

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'favored',
        ])->assertStatus(422)->assertJsonValidationErrors('client');

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'favored',
            'client_name' => 'Seu João da padaria',
        ])->assertCreated();

        $this->assertDatabaseHas('favored_transactions', ['client_name' => 'Seu João da padaria', 'client_id' => null]);
    }

    #[Test]
    public function closing_the_register_compares_counted_with_expected_cash(): void
    {
        $this->openRegister(50);
        $product = $this->product(['total_amount' => 12.5, 'amount' => 12.5]);

        foreach (['cash', 'cash', 'pix'] as $method) {
            $this->actingAs($this->user)->postJson($this->url('sell'), [
                'items' => [['product' => $product->uuid, 'quantity' => 1]],
                'payment_method' => $method,
            ])->assertCreated();
        }

        $response = $this->actingAs($this->user)->postJson($this->url('register.close'), [
            'counted_cash_amount' => 70,
        ])->assertOk();

        $response->assertJsonPath('data.expected_cash_amount', 75)
            ->assertJsonPath('data.difference_amount', -5)
            ->assertJsonPath('data.sales_count', 3)
            ->assertJsonPath('data.status', CashRegisterSession::STATUS_CLOSED);

        $this->actingAs($this->user)->getJson($this->url('state'))->assertJsonPath('data.register', null);

        // Relatório de fechamento para imprimir, com a falta registrada.
        $this->actingAs($this->user)->get($response->json('data.report_url'))
            ->assertOk()
            ->assertSee('FECHAMENTO DE CAIXA')
            ->assertSee('R$ 75,00')
            ->assertSee('FALTA DE R$ 5,00');
    }

    #[Test]
    public function the_register_report_shows_a_partial_reading_and_is_per_company(): void
    {
        $this->openRegister(50);
        $this->actingAs($this->user)->postJson($this->url('register.movement'), ['type' => 'sangria', 'amount' => 20, 'reason' => 'Depósito banco'])->assertCreated();
        $session = CashRegisterSession::firstOrFail();

        $this->actingAs($this->user)->get($this->url('register.report', ['session' => $session->uuid]))
            ->assertOk()
            ->assertSee('LEITURA PARCIAL DO CAIXA')
            ->assertSee('Depósito banco')
            ->assertSee('R$ 30,00'); // 50 − 20

        $other = Company::factory()->create(['retail_enabled' => true]);
        $this->user->companies()->attach($other->id);
        $this->actingAs($this->user)
            ->get(route('admin.pos.register.report', ['company' => $other->uuid, 'session' => $session->uuid]))
            ->assertNotFound();
    }

    #[Test]
    public function a_user_cannot_open_two_registers(): void
    {
        $this->openRegister();

        $this->actingAs($this->user)->postJson($this->url('register.open'), ['opening_amount' => 0])
            ->assertStatus(422);
    }

    #[Test]
    public function the_receipt_is_rendered_only_for_the_same_company(): void
    {
        $this->openRegister();
        $product = $this->product(['name' => 'Café 500g']);

        $uuid = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'cash',
            'received_amount' => 20,
        ])->json('data.order.uuid');

        $this->actingAs($this->user)->get($this->url('receipt', ['order' => $uuid]))
            ->assertOk()
            ->assertSee('Café 500g')
            ->assertSee('NÃO É DOCUMENTO FISCAL');

        $other = Company::factory()->create(['retail_enabled' => true]);
        $this->user->companies()->attach($other->id);

        $this->actingAs($this->user)
            ->get(route('admin.pos.receipt', ['company' => $other->uuid, 'order' => $uuid]))
            ->assertNotFound();
    }

    #[Test]
    public function the_sale_can_run_without_register_when_disabled_in_settings(): void
    {
        $this->company->update(['retail_settings' => ['require_open_register' => false]]);
        $product = $this->product();

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payment_method' => 'debit',
        ])->assertCreated();
    }

    #[Test]
    public function a_sale_can_be_split_between_payment_methods(): void
    {
        $this->openRegister(100);
        $product = $this->product(['total_amount' => 67.06, 'amount' => 67.06]);

        $response = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [
                ['method' => 'pix', 'amount' => 20],
                ['method' => 'cash', 'amount' => 50],
            ],
        ])->assertCreated();

        $response->assertJsonPath('data.order.change_amount', 2.94)
            ->assertJsonPath('data.order.payment_method', 'cash');

        $order = Order::where('uuid', $response->json('data.order.uuid'))->firstOrFail();
        $this->assertEquals(50, (float) $order->received_amount);
        $this->assertEquals(['cash' => 47.06, 'pix' => 20.0], $order->payments->pluck('amount', 'method')->map(fn ($v) => (float) $v)->sortKeys()->all());

        $this->actingAs($this->user)->getJson($this->url('state'))
            ->assertJsonPath('data.register.totals_by_payment_method.cash', 47.06)
            ->assertJsonPath('data.register.totals_by_payment_method.pix', 20)
            ->assertJsonPath('data.register.expected_cash_amount', 147.06);
    }

    #[Test]
    public function an_open_amount_payment_covers_the_rest(): void
    {
        $this->openRegister();
        $product = $this->product(['total_amount' => 30, 'amount' => 30]);

        $uuid = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'debit', 'amount' => 10], ['method' => 'credit']],
        ])->assertCreated()->json('data.order.uuid');

        $payments = Order::where('uuid', $uuid)->firstOrFail()->payments->pluck('amount', 'method');
        $this->assertEquals(20, (float) $payments['credit']);
    }

    #[Test]
    public function split_payments_are_validated(): void
    {
        $this->openRegister();
        $product = $this->product(['total_amount' => 30, 'amount' => 30]);
        $sell = fn (array $payments) => $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => $payments,
        ]);

        // Falta dinheiro
        $sell([['method' => 'pix', 'amount' => 10]])->assertStatus(422)->assertJsonValidationErrors('payments');
        // Só dinheiro pode gerar troco
        $sell([['method' => 'pix', 'amount' => 40]])->assertStatus(422)->assertJsonValidationErrors('payments');
        // Fiado não combina com outra forma
        $sell([['method' => 'cash', 'amount' => 10], ['method' => 'favored']])->assertStatus(422)->assertJsonValidationErrors('payments');
        // Forma inexistente
        $sell([['method' => 'bitcoin']])->assertStatus(422)->assertJsonValidationErrors('payments');

        $this->assertSame(0, Order::count());
        $this->assertSame(20, $product->fresh()->quantity);
    }

    #[Test]
    public function withdrawals_and_supplies_change_the_expected_cash(): void
    {
        $this->openRegister(100);
        $product = $this->product(['total_amount' => 50, 'amount' => 50]);
        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'cash']],
        ])->assertCreated();

        $this->actingAs($this->user)->postJson($this->url('register.movement'), ['type' => 'suprimento', 'amount' => 30, 'reason' => 'Troco'])
            ->assertCreated()->assertJsonPath('data.register.expected_cash_amount', 180);

        $this->actingAs($this->user)->postJson($this->url('register.movement'), ['type' => 'sangria', 'amount' => 120, 'reason' => 'Cofre'])
            ->assertCreated()->assertJsonPath('data.register.expected_cash_amount', 60);

        // Não dá para tirar mais do que tem na gaveta
        $this->actingAs($this->user)->postJson($this->url('register.movement'), ['type' => 'sangria', 'amount' => 61])
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->actingAs($this->user)->postJson($this->url('register.close'), ['counted_cash_amount' => 60])
            ->assertOk()
            ->assertJsonPath('data.difference_amount', 0)
            ->assertJsonPath('data.supplies_amount', 30)
            ->assertJsonPath('data.withdrawals_amount', 120);
    }

    #[Test]
    public function a_finished_sale_can_be_cancelled_while_the_register_is_open(): void
    {
        $this->openRegister(0);
        $product = $this->product(['total_amount' => 10, 'amount' => 10, 'quantity' => 5]);
        $number = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 2]],
            'payments' => [['method' => 'cash']],
        ])->json('data.order.number');

        $this->assertSame(3, $product->fresh()->quantity);

        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $number, 'reason' => 'x'])
            ->assertStatus(422);

        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $number, 'reason' => 'Cliente desistiu'])
            ->assertOk()
            ->assertJsonPath('data.register.sales_count', 0)
            ->assertJsonPath('data.register.cancelled_count', 1)
            ->assertJsonPath('data.register.expected_cash_amount', 0);

        $this->assertSame(5, $product->fresh()->quantity);
        $this->assertDatabaseHas('orders', ['id' => $number, 'status' => Order::STATUS_CANCELLED, 'cancellation_reason' => 'Cliente desistiu']);

        // Duas vezes não
        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $number, 'reason' => 'De novo'])
            ->assertStatus(422);
    }

    #[Test]
    public function cancelling_a_favored_sale_removes_the_debt_unless_it_was_paid(): void
    {
        $this->openRegister(0);
        $product = $this->product(['total_amount' => 10, 'amount' => 10]);
        $sell = fn () => $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'favored']],
            'client_name' => 'Seu Zé',
        ])->json('data.order.number');

        $first = $sell();
        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $first, 'reason' => 'Lançado errado'])->assertOk();
        $this->assertDatabaseMissing('favored_transactions', ['order_id' => $first]);

        $second = $sell();
        FavoredTransaction::where('order_id', $second)->update(['favored_paid_amount' => 5]);
        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $second, 'reason' => 'Lançado errado'])
            ->assertStatus(422)->assertJsonValidationErrors('order');
    }

    #[Test]
    public function sales_from_other_registers_or_companies_cannot_be_cancelled(): void
    {
        $this->openRegister(0);
        $product = $this->product();
        $number = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'pix']],
        ])->json('data.order.number');

        $other = User::factory()->create();
        $other->companies()->attach($this->company->id);
        $this->actingAs($other)->postJson($this->url('register.open'), ['opening_amount' => 0])->assertCreated();

        $this->actingAs($other)->postJson($this->url('cancel'), ['number' => $number, 'reason' => 'Tentativa'])
            ->assertStatus(422)->assertJsonValidationErrors('order');

        $this->assertDatabaseHas('orders', ['id' => $number, 'status' => Order::STATUS_DELIVERED]);
    }

    #[Test]
    public function the_same_sale_sent_twice_is_registered_once(): void
    {
        // Queda de conexão na hora de finalizar: o caixa reenvia a mesma venda.
        $product = $this->product(['quantity' => 20]);
        $this->openRegister();
        $sale = [
            'items' => [['product' => $product->uuid, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 50]],
            'sale_uuid' => $uuid = (string) Str::uuid(),
        ];

        $first = $this->actingAs($this->user)->postJson($this->url('sell'), $sale)->assertCreated();
        $first->assertJsonPath('data.replayed', false);

        $again = $this->actingAs($this->user)->postJson($this->url('sell'), $sale)->assertOk();
        $again->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.order.number', $first->json('data.order.number'))
            ->assertJsonPath('data.order.change_amount', 20);

        $this->assertSame(1, Order::where('company_id', $this->company->id)->count());
        $this->assertSame($uuid, Order::sole()->uuid);
        $this->assertSame(17, $product->fresh()->quantity);
        $this->assertSame(1, OrderPayment::count());
        $this->assertSame(30.0, (float) $again->json('data.register.sales_total'));

        // Outra venda, com outro identificador, entra normalmente.
        $this->actingAs($this->user)->postJson($this->url('sell'), array_merge($sale, ['sale_uuid' => (string) Str::uuid()]))->assertCreated();
        $this->assertSame(14, $product->fresh()->quantity);
    }

    #[Test]
    public function a_sale_identifier_from_another_store_is_refused(): void
    {
        $other = Company::factory()->create(['retail_enabled' => true]);
        $foreign = Order::forceCreate([
            'uuid' => $uuid = (string) Str::uuid(), 'company_id' => $other->id,
            'status' => Order::STATUS_DELIVERED, 'subtotal' => 10, 'discount_amount' => 0, 'fee_amount' => 0, 'total_amount' => 10,
        ]);
        $product = $this->product();
        $this->openRegister();

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'cash']],
            'sale_uuid' => $uuid,
        ])->assertUnprocessable()->assertJsonValidationErrors('sale_uuid');

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'cash']],
            'sale_uuid' => 'nao-e-uuid',
        ])->assertUnprocessable()->assertJsonValidationErrors('sale_uuid');

        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame($other->id, $foreign->fresh()->company_id);
    }
}
