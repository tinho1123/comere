<?php

namespace Tests\Feature\Retail;

use App\Filament\Admin\Pages\RetailModuleSettings;
use App\Models\Client;
use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\FavoredTransaction;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use App\Support\ScaleLabel;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeSefaz;
use Tests\TestCase;

class ScaleTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->scale();
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);
    }

    private function scale(string $type = ScaleLabel::VALUE_PRICE, int $codeLength = 4, bool $enabled = true): ScaleLabel
    {
        $this->company->update(['retail_settings' => array_merge($this->company->retail_settings ?? [], [
            'scale_enabled' => $enabled,
            'scale_prefix' => '2',
            'scale_code_length' => $codeLength,
            'scale_value_type' => $type,
        ])]);

        return new ScaleLabel('2', $codeLength, $type);
    }

    private function product(array $overrides = []): Product
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Frios']);

        return Product::forceCreate(array_merge([
            'company_id' => $this->company->id,
            'category_id' => $category->id,
            'name' => 'Queijo Minas',
            'description' => '',
            'amount' => 29.90,
            'discounts' => 0,
            'total_amount' => 29.90,
            'cost' => 20,
            'quantity' => 10,
            'unit_type' => Product::KG,
            'scale_code' => 12,
            'active' => true,
        ], $overrides));
    }

    private function url(string $name, array $extra = []): string
    {
        return route('admin.pos.'.$name, array_merge(['company' => $this->company->uuid], $extra));
    }

    private function sell(array $items, array $extra = [])
    {
        $this->actingAs($this->user)->postJson($this->url('register.open'), ['opening_amount' => 0])->assertCreated();

        return $this->actingAs($this->user)->postJson($this->url('sell'), array_merge([
            'items' => $items,
            'payments' => [['method' => 'pix']],
        ], $extra));
    }

    #[Test]
    public function label_formats_are_parsed_and_checked(): void
    {
        foreach ([4, 5, 6] as $codeLength) {
            $price = new ScaleLabel('2', $codeLength, ScaleLabel::VALUE_PRICE);
            $this->assertSame(['code' => 12, 'value' => 15.9], $price->parse($price->make(12, 15.90)));

            $weight = new ScaleLabel('2', $codeLength, ScaleLabel::VALUE_WEIGHT);
            $this->assertSame(['code' => 345, 'value' => 0.532], $weight->parse($weight->make(345, 0.532)));
        }

        $label = new ScaleLabel;
        $good = $label->make(12, 15.90);
        $this->assertNull($label->parse(substr($good, 0, 12).((int) $good[12] + 1) % 10)); // dígito errado
        $this->assertNull($label->parse('7891000100103')); // EAN comum
        $this->assertNull($label->parse('201230001234')); // 12 dígitos
    }

    #[Test]
    public function pdv_lookup_returns_the_product_with_weight_and_total_from_the_label(): void
    {
        $this->product();
        $code = (new ScaleLabel)->make(12, 15.90);

        $this->actingAs($this->user)->getJson($this->url('products', ['q' => $code]))
            ->assertOk()
            ->assertJsonPath('exact', true)
            ->assertJsonPath('data.0.name', 'Queijo Minas')
            ->assertJsonPath('data.0.unit_type', 'kg')
            ->assertJsonPath('data.0.scale.total', 15.9)
            ->assertJsonPath('data.0.scale.quantity', 0.532);

        $this->actingAs($this->user)->getJson($this->url('products', ['q' => (new ScaleLabel)->make(99, 5)]))
            ->assertStatus(422);
    }

    #[Test]
    public function price_label_sells_the_label_price_and_takes_the_weight_from_stock(): void
    {
        $cheese = $this->product();
        $label = (new ScaleLabel)->make(12, 15.90);

        $response = $this->sell([['label' => $label], ['label' => $label]])->assertCreated();

        $order = Order::with('items')->findOrFail($response->json('data.order.number'));
        $this->assertSame(31.80, (float) $order->total_amount);
        $this->assertCount(2, $order->items); // cada etiqueta é uma linha
        $this->assertSame(0.532, $order->items[0]->quantity);
        $this->assertSame(15.90, (float) $order->items[0]->total_amount);
        $this->assertSame(8.936, $cheese->fresh()->quantity);
    }

    #[Test]
    public function weight_label_multiplies_by_the_kilo_price(): void
    {
        $this->scale(ScaleLabel::VALUE_WEIGHT, 5);
        $cheese = $this->product();

        $response = $this->sell([['label' => (new ScaleLabel('2', 5, ScaleLabel::VALUE_WEIGHT))->make(12, 0.250)]])->assertCreated();

        $this->assertSame(7.48, (float) $response->json('data.order.total_amount')); // 0,250 × 29,90 = 7,475
        $this->assertSame(9.75, $cheese->fresh()->quantity);
    }

    #[Test]
    public function typed_weight_is_accepted_only_for_kilo_products(): void
    {
        $cheese = $this->product();
        $soda = $this->product(['name' => 'Refrigerante', 'unit_type' => Product::UNIT, 'scale_code' => null, 'amount' => 8, 'total_amount' => 8]);

        $this->sell([['product' => $cheese->uuid, 'quantity' => 0.35], ['product' => $soda->uuid, 'quantity' => 2]])
            ->assertCreated()
            ->assertJsonPath('data.order.total_amount', 26.47); // 10,465 → 10,47 + 16,00

        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $soda->uuid, 'quantity' => 1.5]],
            'payments' => [['method' => 'pix']],
        ])->assertStatus(422)->assertJsonValidationErrors('items');
    }

    #[Test]
    public function favored_price_overrides_the_label_total(): void
    {
        $this->product(['favored_price' => 32.00]);
        $client = Client::factory()->create();
        $client->companies()->attach($this->company->id, ['is_active' => true]);

        $response = $this->sell([['label' => (new ScaleLabel)->make(12, 15.90)]], [
            'payments' => [['method' => 'favored']],
            'client' => $client->uuid,
        ])->assertCreated();

        $this->assertSame(17.02, (float) $response->json('data.order.total_amount')); // 0,532 × 32,00
        $this->assertSame(0.532, FavoredTransaction::firstOrFail()->quantity);
    }

    #[Test]
    public function labels_are_refused_when_the_scale_is_off(): void
    {
        $this->scale(enabled: false);
        $this->product();

        $this->sell([['label' => (new ScaleLabel)->make(12, 15.90)]])
            ->assertStatus(422)->assertJsonValidationErrors('items');
    }

    #[Test]
    public function cancelling_restores_the_weight(): void
    {
        $cheese = $this->product();
        $number = $this->sell([['label' => (new ScaleLabel)->make(12, 15.90)]])->assertCreated()->json('data.order.number');

        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $number, 'reason' => 'Cliente desistiu'])->assertOk();

        $this->assertSame(10, $cheese->fresh()->quantity);
    }

    #[Test]
    public function nfce_goes_out_in_kg_with_values_that_match(): void
    {
        $this->app->instance(SoapInterface::class, new FakeSefaz);
        CompanyFiscalSetting::create([
            'company_id' => $this->company->id, 'nfce_enabled' => true, 'environment' => 2,
            'cnpj' => '98765432000110', 'state_registration' => '12345678', 'legal_name' => 'Mercadinho Teste LTDA',
            'tax_regime' => 1, 'street' => 'Rua A', 'number' => '1', 'district' => 'Centro', 'city' => 'Cabo Frio',
            'city_ibge_code' => '3300704', 'state' => 'RJ', 'zip' => '28900000', 'csc_id' => '000001', 'csc' => 'CSCTESTE1234567890',
            'certificate' => base64_encode(file_get_contents(base_path('tests/Fixtures/nfce/certificado-teste.pfx'))),
            'certificate_password' => 'teste123', 'certificate_cnpj' => '98765432000110', 'certificate_valid_until' => now()->addYears(5),
        ]);
        $this->product(['ncm' => '04069020']);

        $this->sell([['label' => (new ScaleLabel)->make(12, 15.90)]])
            ->assertCreated()
            ->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_AUTHORIZED);

        $xml = FiscalDocument::firstOrFail()->xml;
        $this->assertStringContainsString('<uCom>KG</uCom>', $xml);
        $this->assertMatchesRegularExpression('/<qCom>0\.5320?<\/qCom>/', $xml);
        $this->assertStringContainsString('<vProd>15.90</vProd>', $xml);
        preg_match('/<vUnCom>([\d.]+)<\/vUnCom>/', $xml, $m);
        $this->assertEqualsWithDelta(15.90, round(0.532 * (float) $m[1], 2), 0.001);
    }

    #[Test]
    public function scale_settings_are_saved_from_the_panel(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        Livewire::test(RetailModuleSettings::class)
            ->fillForm(['scale_enabled' => true, 'scale_prefix' => '2', 'scale_code_length' => 5, 'scale_value_type' => ScaleLabel::VALUE_WEIGHT])
            ->call('save')
            ->assertHasNoFormErrors();

        $label = $this->company->fresh()->retailSettings()->scaleLabel();
        $this->assertSame(5, $label->codeLength);
        $this->assertSame(ScaleLabel::VALUE_WEIGHT, $label->valueType);
    }
}
