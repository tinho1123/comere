<?php

namespace Tests\Feature\Retail;

use App\Filament\Admin\Pages\RetailModuleSettings;
use App\Filament\Admin\Resources\OrderPaymentResource\Pages\ListOrderPayments;
use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use App\Support\PixBrCode;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeSefaz;
use Tests\TestCase;

class PixCardTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);

        $this->product = Product::forceCreate([
            'company_id' => $this->company->id,
            'category_id' => ProductsCategories::firstOrCreate(['name' => 'Mercearia'])->id,
            'name' => 'Arroz 5kg', 'description' => '', 'amount' => 25, 'discounts' => 0, 'total_amount' => 25,
            'quantity' => 50, 'active' => true, 'ncm' => '10063021',
        ]);
    }

    private function configurePix(): void
    {
        $this->company->update(['retail_settings' => array_merge($this->company->retail_settings ?? [], [
            'pix_key' => '11222333000181',
            'pix_merchant_name' => 'Mercadinho São João',
            'pix_merchant_city' => 'Cabo Frio',
        ])]);
    }

    private function url(string $name, array $extra = [], ?Company $company = null): string
    {
        return route('admin.pos.'.$name, array_merge(['company' => ($company ?? $this->company)->uuid], $extra));
    }

    private function sell(array $payments, int $quantity = 2)
    {
        $this->actingAs($this->user)->postJson($this->url('register.open'), ['opening_amount' => 0]);

        return $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $this->product->uuid, 'quantity' => $quantity]],
            'payments' => $payments,
        ]);
    }

    #[Test]
    public function br_code_follows_the_central_bank_standard(): void
    {
        // Exemplo do manual do BR Code (Banco Central): CRC 1D3D.
        $this->assertSame('1D3D', PixBrCode::crc16('00020126580014br.gov.bcb.pix0136123e4567-e12b-12d1-a456-4266554400005204000053039865802BR5913Fulano de Tal6008BRASILIA62070503***6304'));

        $payload = PixBrCode::payload('+5522998765432', 'Mercadinho São João Ltda ME Muito Comprido', 'Cabo Frio', 15.9, 'PDV-123 abc');
        $parsed = PixBrCode::parse($payload);

        $this->assertTrue($parsed['crc_ok']);
        $this->assertSame('+5522998765432', $parsed['key']);
        $this->assertSame(15.9, $parsed['amount']);
        $this->assertSame('MERCADINHO SAO JOAO LTDA', $parsed['name']); // sem acento, até 25
        $this->assertSame('CABO FRIO', $parsed['city']);
        $this->assertSame('PDV123abc', $parsed['txid']);
    }

    #[Test]
    public function pix_keys_are_normalized(): void
    {
        $this->assertSame(['type' => 'cpf', 'key' => '52998224725'], PixBrCode::normalizeKey('529.982.247-25'));
        $this->assertSame(['type' => 'cnpj', 'key' => '11222333000181'], PixBrCode::normalizeKey('11.222.333/0001-81'));
        $this->assertSame(['type' => 'phone', 'key' => '+5522998765432'], PixBrCode::normalizeKey('(22) 99876-5432'));
        $this->assertSame(['type' => 'phone', 'key' => '+5522998765432'], PixBrCode::normalizeKey('+55 22 99876-5432'));
        $this->assertSame(['type' => 'email', 'key' => 'loja@exemplo.com'], PixBrCode::normalizeKey('Loja@Exemplo.com'));
        $this->assertSame('random', PixBrCode::normalizeKey('123E4567-E12B-12D1-A456-426655440000')['type']);
        $this->assertNull(PixBrCode::normalizeKey('11.111.111/1111-11'));
        $this->assertNull(PixBrCode::normalizeKey('123'));
    }

    #[Test]
    public function pdv_generates_the_pix_qr_with_the_exact_amount(): void
    {
        $this->actingAs($this->user)->getJson($this->url('pix', ['amount' => 50]))->assertStatus(422);

        $this->configurePix();
        $data = $this->actingAs($this->user)->getJson($this->url('pix', ['amount' => 50.5]))->assertOk()->json('data');

        $parsed = PixBrCode::parse($data['payload']);
        $this->assertTrue($parsed['crc_ok']);
        $this->assertSame(50.5, $parsed['amount']);
        $this->assertSame('11222333000181', $parsed['key']);
        $this->assertSame($data['txid'], $parsed['txid']);
        $this->assertStringContainsString('<svg', $data['svg']);

        // Outra loja (a que o usuário não pertence) não gera Pix.
        $other = Company::factory()->create(['retail_enabled' => true]);
        $this->actingAs($this->user)->getJson($this->url('pix', ['amount' => 10], $other))->assertStatus(403);
    }

    #[Test]
    public function sale_keeps_pix_id_and_card_details_for_reconciliation(): void
    {
        $this->sell([
            ['method' => 'pix', 'amount' => 20, 'pix_txid' => 'PDV2612151030ABC123'],
            ['method' => 'credit', 'amount' => 15, 'card_brand' => 'visa', 'nsu' => '000123', 'authorization_code' => 'A1B2C3'],
            ['method' => 'credit', 'amount' => 15, 'card_brand' => 'visa', 'nsu' => '000456 <x>'],
        ])->assertCreated();

        $pix = OrderPayment::where('method', 'pix')->firstOrFail();
        $this->assertSame('PDV2612151030ABC123', $pix->pix_txid);
        $this->assertNull($pix->nsu);

        $credit = OrderPayment::where('method', 'credit')->firstOrFail();
        $this->assertSame(30.0, (float) $credit->amount);
        $this->assertSame('visa', $credit->card_brand);
        $this->assertSame('000123, 000456x', $credit->nsu);
    }

    #[Test]
    public function invalid_card_brand_is_refused(): void
    {
        $this->sell([['method' => 'debit', 'card_brand' => 'banana']])->assertStatus(422);
    }

    #[Test]
    public function nfce_carries_card_brand_and_authorization(): void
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

        $this->sell([['method' => 'debit', 'card_brand' => 'elo', 'nsu' => '777', 'authorization_code' => 'AUT99']])
            ->assertCreated()
            ->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_AUTHORIZED);

        $xml = FiscalDocument::firstOrFail()->xml;
        $this->assertMatchesRegularExpression('/<card><tpIntegra>2<\/tpIntegra><tBand>07<\/tBand><cAut>AUT99<\/cAut><\/card>/', $xml);
    }

    #[Test]
    public function settings_store_the_normalized_pix_key_and_refuse_invalid_ones(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        Livewire::test(RetailModuleSettings::class)
            ->fillForm(['pix_key' => '123', 'pix_merchant_name' => 'Loja', 'pix_merchant_city' => 'Cabo Frio'])
            ->call('save')
            ->assertHasFormErrors(['pix_key']);

        Livewire::test(RetailModuleSettings::class)
            ->fillForm(['pix_key' => '(22) 99876-5432', 'pix_merchant_name' => 'Mercadinho', 'pix_merchant_city' => 'Cabo Frio', 'card_ask_details' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = $this->company->fresh()->retailSettings();
        $this->assertSame('+5522998765432', $settings->get('pix_key'));
        $this->assertTrue($settings->pixEnabled());
        $this->assertTrue($settings->bool('card_ask_details'));
    }

    #[Test]
    public function reconciliation_lists_card_and_pix_of_this_store_only(): void
    {
        $this->sell([['method' => 'pix', 'pix_txid' => 'PDVABC']])->assertCreated();
        $this->sell([['method' => 'cash']])->assertCreated();
        $cancelled = Order::findOrFail($this->sell([['method' => 'debit', 'nsu' => '999']])->assertCreated()->json('data.order.number'));
        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $cancelled->id, 'reason' => 'Cliente desistiu'])->assertOk();

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        $pix = OrderPayment::where('method', 'pix')->firstOrFail();
        Livewire::test(ListOrderPayments::class)
            ->assertCanSeeTableRecords([$pix])
            ->assertCountTableRecords(1);
    }
}
