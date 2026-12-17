<?php

namespace Tests\Feature\Retail;

use App\Filament\Admin\Pages\CounterTest;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use App\Services\Retail\CounterDiagnosis;
use App\Support\ScaleLabel;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CounterTestTest extends TestCase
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

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    private function product(array $overrides = [], ?Company $company = null): Product
    {
        return Product::forceCreate(array_merge([
            'company_id' => ($company ?? $this->company)->id,
            'category_id' => ProductsCategories::firstOrCreate(['name' => 'Mercearia'])->id,
            'name' => 'Arroz 5kg',
            'description' => '',
            'amount' => 27.90,
            'discounts' => 0,
            'total_amount' => 27.90,
            'quantity' => 10,
            'active' => true,
        ], $overrides));
    }

    private function scale(array $settings = []): void
    {
        $this->company->update(['retail_settings' => array_merge((array) $this->company->retail_settings, [
            'scale_enabled' => true, 'scale_prefix' => '2', 'scale_code_length' => 4, 'scale_value_type' => ScaleLabel::VALUE_PRICE,
        ], $settings)]);
        $this->company->refresh();
    }

    private function inspect(string $code): array
    {
        return app(CounterDiagnosis::class)->inspect($this->company->fresh(), $code);
    }

    #[Test]
    public function a_registered_barcode_shows_the_product_the_register_will_sell(): void
    {
        $this->product(['barcode' => '7891234567895']);
        $this->product(['name' => 'Biscoito antigo', 'barcode' => '7891000100103', 'active' => false]);

        $found = $this->inspect(" 7891234567895\n");
        $this->assertSame('ok', $found['status']);
        $this->assertSame('Arroz 5kg', $found['title']);
        $this->assertStringContainsString('R$ 27,90', $found['lines'][0]);

        $inactive = $this->inspect('7891000100103');
        $this->assertSame('warn', $inactive['status']);
        $this->assertStringContainsString('inativo', $inactive['lines'][1]);
    }

    #[Test]
    public function it_tells_a_bad_read_from_a_product_that_is_not_registered(): void
    {
        $this->product(['barcode' => '7891234567895'], Company::factory()->create());

        // Válido, mas o produto é de outra loja.
        $missing = $this->inspect('7891234567895');
        $this->assertSame('warn', $missing['status']);
        $this->assertSame('Leitura certa, produto não cadastrado', $missing['title']);

        $bad = $this->inspect('7891234567890');
        $this->assertSame('error', $bad['status']);
        $this->assertStringContainsString('dígito verificador', $bad['lines'][0]);

        $layout = $this->inspect('789ç234');
        $this->assertSame('error', $layout['status']);
        $this->assertStringContainsString('idioma do teclado', $layout['lines'][1]);

        $this->assertSame('error', $this->inspect('   ')['status']);
    }

    #[Test]
    public function a_scale_label_shows_the_weight_and_price_math(): void
    {
        $this->product(['name' => 'Banana Prata', 'unit_type' => Product::KG, 'amount' => 6.99, 'total_amount' => 6.99, 'scale_code' => 12]);

        $this->scale(['scale_value_type' => ScaleLabel::VALUE_WEIGHT]);
        $weight = $this->inspect((new ScaleLabel('2', 4, ScaleLabel::VALUE_WEIGHT))->make(12, 1.235));
        $this->assertSame('ok', $weight['status']);
        $this->assertSame('Banana Prata', $weight['title']);
        $this->assertSame('1,235 kg × R$ 6,99 o kg = R$ 8,63', $weight['lines'][0]);

        $this->scale(['scale_value_type' => ScaleLabel::VALUE_PRICE]);
        $price = $this->inspect((new ScaleLabel('2', 4, ScaleLabel::VALUE_PRICE))->make(12, 13.98));
        $this->assertSame('Total da etiqueta R$ 13,98 ÷ R$ 6,99 o kg = 2,000 kg', $price['lines'][0]);
    }

    #[Test]
    public function it_points_to_the_scale_setting_that_is_wrong(): void
    {
        $this->product(['name' => 'Banana Prata', 'unit_type' => Product::KG, 'amount' => 6.99, 'total_amount' => 6.99, 'scale_code' => 12]);
        $label = (new ScaleLabel('2', 5, ScaleLabel::VALUE_PRICE))->make(12, 8.63);

        // Balança desligada.
        $off = $this->inspect($label);
        $this->assertSame('warn', $off['status']);
        $this->assertStringContainsString('balança está desligada', $off['title']);

        // A balança imprime 5 dígitos de código, mas a loja configurou 4.
        $this->scale(['scale_code_length' => 4]);
        $wrongLength = $this->inspect($label);
        $this->assertSame('warn', $wrongLength['status']);
        $this->assertStringContainsString('Com o código de 5 dígitos, esta etiqueta seria "Banana Prata"', $wrongLength['lines'][1]);

        // A etiqueta traz o preço, mas a loja configurou peso: R$ 863,00 vira 86,3 kg.
        $this->scale(['scale_code_length' => 5, 'scale_value_type' => ScaleLabel::VALUE_WEIGHT]);
        $wrongType = $this->inspect((new ScaleLabel('2', 5, ScaleLabel::VALUE_PRICE))->make(12, 863.00));
        $this->assertSame('warn', $wrongType['status']);
        $this->assertStringContainsString('Troque "A etiqueta traz"', implode(' ', $wrongType['lines']));

        // Etiqueta com dígito verificador errado.
        $this->assertSame('error', $this->inspect(substr($label, 0, 12).((int) $label[12] + 1) % 10)['status']);
    }

    #[Test]
    public function the_page_tests_codes_and_saves_the_paper_width(): void
    {
        $this->product(['barcode' => '7891234567895']);
        $this->product(['name' => 'Banana Prata', 'unit_type' => Product::KG, 'scale_code' => 12]);
        $this->scale();

        $this->get(CounterTest::getUrl())->assertOk()
            ->assertSee('Imprimir cupom de teste')
            ->assertSee('Etiqueta de Banana Prata (código 12)', false);

        $page = Livewire::test(CounterTest::class)->assertSet('paper', 80);
        $this->assertSame('Arroz 5kg', $page->instance()->inspect('7891234567895')['title']);

        $page->call('setPaper', 58)->assertSet('paper', 58)->assertNotified();
        $this->assertSame(58, $this->company->fresh()->retailSettings()->paperWidth());
        // O resto da configuração fica como estava.
        $this->assertTrue($this->company->fresh()->retailSettings()->bool('scale_enabled'));
    }

    #[Test]
    public function receipts_follow_the_paper_width(): void
    {
        $test = route('admin.pos.test-print', ['company' => $this->company->uuid]);

        $this->get($test)->assertOk()->assertSee('size: 80mm auto', false)->assertSee('CUPOM DE TESTE')->assertSee('<svg', false);

        $this->company->update(['retail_settings' => array_merge((array) $this->company->retail_settings, ['receipt_paper_width' => 58])]);

        $this->get($test)->assertOk()->assertSee('size: 58mm auto', false)->assertSee('bobina de 58 mm');
    }

    #[Test]
    public function only_retail_stores_and_their_users_can_use_it(): void
    {
        $restaurant = Company::factory()->create();
        $this->user->companies()->attach($restaurant->id);
        $this->get(route('admin.pos.test-print', ['company' => $restaurant->uuid]))->assertForbidden();

        $other = Company::factory()->create(['retail_enabled' => true]);
        $this->get(route('admin.pos.test-print', ['company' => $other->uuid]))->assertForbidden();

        Filament::setTenant($restaurant);
        $this->assertFalse(CounterTest::canAccess());
    }
}
