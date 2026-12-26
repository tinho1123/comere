<?php

namespace Tests\Feature\Fiscal;

use App\Filament\Admin\Pages\NfceSettings;
use App\Filament\Admin\Resources\FiscalDocumentResource\Pages\ListFiscalDocuments;
use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use App\Services\Fiscal\NfceService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeSefaz;
use Tests\TestCase;

class NfceTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private FakeSefaz $sefaz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);

        $this->sefaz = new FakeSefaz;
        $this->app->instance(SoapInterface::class, $this->sefaz);
    }

    private function pfx(): string
    {
        return file_get_contents(base_path('tests/Fixtures/nfce/certificado-teste.pfx'));
    }

    private function configure(array $overrides = []): CompanyFiscalSetting
    {
        return CompanyFiscalSetting::create(array_merge([
            'company_id' => $this->company->id,
            'nfce_enabled' => true,
            'environment' => CompanyFiscalSetting::ENV_HOMOLOGATION,
            'cnpj' => '98765432000110',
            'state_registration' => '12345678',
            'legal_name' => 'Mercadinho Teste LTDA',
            'trade_name' => 'Mercadinho Teste',
            'tax_regime' => CompanyFiscalSetting::REGIME_SIMPLES,
            'street' => 'Rua das Flores',
            'number' => '10',
            'district' => 'Centro',
            'city' => 'Cabo Frio',
            'city_ibge_code' => '3300704',
            'state' => 'RJ',
            'zip' => '28900000',
            'csc_id' => '000001',
            'csc' => 'CSCTESTE1234567890',
            'certificate' => base64_encode($this->pfx()),
            'certificate_password' => 'teste123',
            'certificate_cnpj' => '98765432000110',
            'certificate_holder' => 'Teste',
            'certificate_valid_until' => now()->addYears(5),
        ], $overrides));
    }

    private function product(array $overrides = [], ?Company $company = null): Product
    {
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);

        return Product::forceCreate(array_merge([
            'company_id' => ($company ?? $this->company)->id,
            'category_id' => $category->id,
            'name' => 'Arroz 5kg',
            'description' => '',
            'amount' => 25,
            'discounts' => 0,
            'total_amount' => 25,
            'cost' => 18,
            'quantity' => 20,
            'active' => true,
            'ncm' => '10063021',
        ], $overrides));
    }

    private function url(string $name, array $extra = []): string
    {
        return route('admin.pos.'.$name, array_merge(['company' => $this->company->uuid], $extra));
    }

    private function sell(Product $product, array $extra = [])
    {
        $this->actingAs($this->user)->postJson($this->url('register.open'), ['opening_amount' => 50])->assertCreated();

        return $this->actingAs($this->user)->postJson($this->url('sell'), array_merge([
            'items' => [['product' => $product->uuid, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 60]],
        ], $extra));
    }

    #[Test]
    public function sale_without_fiscal_configuration_keeps_the_non_fiscal_receipt(): void
    {
        $response = $this->sell($this->product())->assertCreated();

        $response->assertJsonPath('data.fiscal', null);
        $this->assertStringContainsString('/cupom/', $response->json('data.order.receipt_url'));
        $this->assertDatabaseCount('fiscal_documents', 0);
    }

    #[Test]
    public function finishing_a_sale_issues_an_authorized_nfce(): void
    {
        $settings = $this->configure();
        $response = $this->sell($this->product(), ['cpf' => '529.982.247-25'])->assertCreated();

        $response->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_AUTHORIZED);
        $this->assertStringContainsString('/nfce/', $response->json('data.order.receipt_url'));

        $doc = FiscalDocument::firstOrFail();
        $this->assertSame($this->company->id, $doc->company_id);
        $this->assertSame(1, (int) $doc->number);
        $this->assertSame(44, strlen($doc->access_key));
        $this->assertStringContainsString('<CPF>52998224725</CPF>', $doc->xml);
        $this->assertStringContainsString('<NCM>10063021</NCM>', $doc->xml);
        $this->assertStringContainsString('<protNFe', $doc->xml);
        $this->assertSame(2, (int) $settings->fresh()->nfce_next_number);

        // DANFCE com QR Code e aviso de homologação
        $this->actingAs($this->user)->get($response->json('data.order.receipt_url'))
            ->assertOk()
            ->assertSee('SEM VALOR FISCAL')
            ->assertSee('529.982.247-25')
            ->assertSee('<svg', false);
    }

    #[Test]
    public function a_resent_sale_does_not_issue_a_second_note(): void
    {
        $this->configure();
        $product = $this->product();
        $uuid = (string) Str::uuid();

        $first = $this->sell($product, ['sale_uuid' => $uuid])->assertCreated();
        $again = $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 60]],
            'sale_uuid' => $uuid,
        ])->assertOk();

        $again->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_AUTHORIZED)
            ->assertJsonPath('data.order.receipt_url', $first->json('data.order.receipt_url'));
        $this->assertSame(1, FiscalDocument::count());
    }

    #[Test]
    public function product_without_ncm_blocks_the_sale_when_nfce_is_active(): void
    {
        $this->configure();

        $this->sell($this->product(['ncm' => null, 'name' => 'Pão de queijo']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseCount('orders', 0);
    }

    #[Test]
    public function invalid_cpf_is_refused(): void
    {
        $this->configure();

        $this->sell($this->product(), ['cpf' => '111.111.111-11'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('cpf');
    }

    #[Test]
    public function without_sefaz_the_note_goes_to_contingency_and_is_transmitted_later(): void
    {
        $this->configure();
        $this->sefaz->mode = 'offline';

        $this->sell($this->product())->assertCreated()
            ->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_CONTINGENCY);

        $doc = FiscalDocument::firstOrFail();
        $this->assertTrue((bool) $doc->contingency);
        $this->assertStringContainsString('<tpEmis>9</tpEmis>', $doc->xml);

        $this->sefaz->mode = 'authorize';
        $this->artisan('fiscal:transmit-pending')->assertSuccessful();

        $this->assertSame(FiscalDocument::STATUS_AUTHORIZED, $doc->fresh()->status);
    }

    #[Test]
    public function rejected_note_does_not_undo_the_sale(): void
    {
        $this->configure();
        $this->sefaz->mode = 'reject';

        $this->sell($this->product())->assertCreated()
            ->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_REJECTED);

        $this->assertDatabaseCount('orders', 1);
        $this->assertStringContainsString('NCM', FiscalDocument::firstOrFail()->status_message);
    }

    #[Test]
    public function cancelling_the_sale_cancels_the_nfce_at_sefaz(): void
    {
        $this->configure();
        $order = Order::findOrFail($this->sell($this->product())->assertCreated()->json('data.order.number'));

        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $order->id, 'reason' => 'Cliente desistiu'])
            ->assertOk();

        $doc = FiscalDocument::firstOrFail();
        $this->assertSame(FiscalDocument::STATUS_CANCELLED, $doc->status);
        $this->assertNotNull($doc->cancel_protocol);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
    }

    #[Test]
    public function after_the_cancel_window_the_sale_is_not_cancelled(): void
    {
        $this->configure();
        $order = Order::findOrFail($this->sell($this->product())->assertCreated()->json('data.order.number'));
        FiscalDocument::query()->update(['issued_at' => now()->subMinutes(31)]);

        $this->actingAs($this->user)->postJson($this->url('cancel'), ['number' => $order->id, 'reason' => 'Cliente desistiu'])
            ->assertUnprocessable();

        $this->assertSame(FiscalDocument::STATUS_AUTHORIZED, FiscalDocument::firstOrFail()->status);
        $this->assertNotSame(Order::STATUS_CANCELLED, $order->fresh()->status);
    }

    #[Test]
    public function danfce_of_another_company_is_not_accessible(): void
    {
        $this->configure();
        $this->sell($this->product())->assertCreated();
        $doc = FiscalDocument::firstOrFail();

        $other = Company::factory()->create(['retail_enabled' => true]);
        $this->user->companies()->attach($other->id);

        $this->actingAs($this->user)
            ->get(route('admin.pos.danfce', ['company' => $other->uuid, 'document' => $doc->uuid]))
            ->assertNotFound();
    }

    #[Test]
    public function settings_page_stores_certificate_encrypted_and_only_enables_when_complete(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        $upload = UploadedFile::fake()->createWithContent('certificado.pfx', $this->pfx());

        // Incompleto: salva, mas não liga
        Livewire::test(NfceSettings::class)
            ->fillForm(['cnpj' => '98.765.432/0001-10', 'nfce_enabled' => true])
            ->set('data.certificate_file', [$upload])
            ->set('data.certificate_password', 'teste123')
            ->call('save')
            ->assertHasNoFormErrors();

        $settings = CompanyFiscalSetting::where('company_id', $this->company->id)->firstOrFail();
        $this->assertFalse((bool) $settings->nfce_enabled);
        $this->assertSame('98765432000110', $settings->certificate_cnpj);
        $this->assertTrue($settings->hasCertificate());
        $raw = \DB::table('company_fiscal_settings')->value('certificate_password');
        $this->assertNotSame('teste123', $raw);

        // Completo: liga
        Livewire::test(NfceSettings::class)
            ->fillForm([
                'state_registration' => '12345678', 'legal_name' => 'Mercadinho Teste LTDA',
                'street' => 'Rua A', 'number' => '1', 'district' => 'Centro', 'city' => 'Cabo Frio',
                'city_ibge_code' => '3300704', 'state' => 'rj', 'zip' => '28900-000',
                'csc_id' => '000001', 'nfce_enabled' => true,
            ])
            ->set('data.csc', 'CSCTESTE1234567890')
            ->call('save')
            ->assertHasNoFormErrors();

        $settings->refresh();
        $this->assertTrue($settings->canIssue());
        $this->assertSame('RJ', $settings->state);
        $this->assertSame('CSCTESTE1234567890', $settings->csc);
    }

    #[Test]
    public function wrong_certificate_password_is_reported(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        Livewire::test(NfceSettings::class)
            ->set('data.certificate_file', [UploadedFile::fake()->createWithContent('c.pfx', $this->pfx())])
            ->set('data.certificate_password', 'errada')
            ->call('save')
            ->assertHasErrors('data.certificate_password');

        $this->assertFalse((bool) CompanyFiscalSetting::where('company_id', $this->company->id)->first()?->hasCertificate());
    }

    #[Test]
    public function fiscal_documents_list_shows_only_own_company_and_retries(): void
    {
        $this->configure();
        $this->sefaz->mode = 'reject';
        $this->sell($this->product())->assertCreated();
        $doc = FiscalDocument::firstOrFail();

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        $this->sefaz->mode = 'authorize';
        Livewire::test(ListFiscalDocuments::class)
            ->assertCanSeeTableRecords([$doc])
            ->filterTable('month')
            ->assertCanSeeTableRecords([$doc])
            ->callTableAction('retry', $doc);

        $this->assertSame(FiscalDocument::STATUS_AUTHORIZED, $doc->fresh()->status);
    }

    #[Test]
    public function service_status_reports_sefaz_online_and_offline(): void
    {
        $settings = $this->configure();
        $service = app(NfceService::class);

        $this->assertTrue($service->serviceStatus($settings)['ok']);

        $this->sefaz->mode = 'offline';
        $this->assertFalse($service->serviceStatus($settings)['ok']);
    }

    #[Test]
    public function next_authorized_sale_transmits_notes_left_in_contingency(): void
    {
        $this->configure();
        $this->sefaz->mode = 'offline';
        $product = $this->product();
        $this->sell($product)->assertCreated()->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_CONTINGENCY);

        $this->sefaz->mode = 'authorize';
        $this->actingAs($this->user)->postJson($this->url('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'pix']],
        ])->assertCreated()->assertJsonPath('data.fiscal.status', FiscalDocument::STATUS_AUTHORIZED);

        $this->assertSame(0, FiscalDocument::where('status', FiscalDocument::STATUS_CONTINGENCY)->count());
        $this->assertSame(2, FiscalDocument::where('status', FiscalDocument::STATUS_AUTHORIZED)->count());
    }
}
