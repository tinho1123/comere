<?php

namespace Tests\Feature\Retail;

use App\Filament\Admin\Pages\NfceSettings;
use App\Filament\Admin\Pages\OpeningChecklist as ChecklistPage;
use App\Filament\Admin\Resources\ProductResource\Pages\ListProducts;
use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\FiscalDocument;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\User;
use App\Services\Retail\OpeningChecklist;
use App\Support\ProductPendency;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpeningChecklistTest extends TestCase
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
        $category = ProductsCategories::firstOrCreate(['name' => 'Mercearia']);

        return Product::forceCreate(array_merge([
            'company_id' => ($company ?? $this->company)->id,
            'category_id' => $category->id,
            'name' => 'Arroz 5kg',
            'description' => '',
            'amount' => 27.90,
            'discounts' => 0,
            'total_amount' => 27.90,
            'quantity' => 10,
            'ncm' => '10063021',
            'active' => true,
        ], $overrides));
    }

    private function fiscal(array $overrides = []): CompanyFiscalSetting
    {
        return CompanyFiscalSetting::create(array_merge([
            'company_id' => $this->company->id,
            'nfce_enabled' => true,
            'environment' => CompanyFiscalSetting::ENV_PRODUCTION,
            'cnpj' => '98765432000110',
            'state_registration' => '12345678',
            'legal_name' => 'Mercadinho Teste LTDA',
            'tax_regime' => CompanyFiscalSetting::REGIME_SIMPLES,
            'street' => 'Rua das Flores', 'number' => '10', 'district' => 'Centro',
            'city' => 'Cabo Frio', 'city_ibge_code' => '3300704', 'state' => 'RJ', 'zip' => '28900000',
            'csc_id' => '000001',
            'csc' => 'CSCPRODUCAO123456',
            'csc_environment' => CompanyFiscalSetting::ENV_PRODUCTION,
            'certificate' => base64_encode(file_get_contents(base_path('tests/Fixtures/nfce/certificado-teste.pfx'))),
            'certificate_password' => 'teste123',
            'certificate_cnpj' => '98765432000110',
            'certificate_valid_until' => now()->addYears(5),
            'nfce_series' => 1,
            'nfce_next_number' => 1,
        ], $overrides));
    }

    private function note(int $environment, int $number, string $status = FiscalDocument::STATUS_AUTHORIZED): FiscalDocument
    {
        return FiscalDocument::create([
            'company_id' => $this->company->id, 'model' => '65', 'environment' => $environment,
            'series' => 1, 'number' => $number, 'status' => $status, 'total_amount' => 10,
        ]);
    }

    private function statuses(): array
    {
        $items = array_merge(...array_values(app(OpeningChecklist::class)->sections($this->company->fresh())));

        return array_column($items, 'status', 'key');
    }

    #[Test]
    public function an_empty_store_lists_what_blocks_the_first_sale(): void
    {
        $statuses = $this->statuses();

        $this->assertSame('todo', $statuses['products']);
        $this->assertSame('todo', $statuses['nfce_config']);
        $this->assertSame('warn', $statuses['pix']);
        $this->assertArrayNotHasKey(ProductPendency::NO_NCM, $statuses);

        $this->get(ChecklistPage::getUrl())->assertOk()
            ->assertSee('Pronto para abrir?')
            ->assertSee('2 pendências')
            ->assertSee('Configurar NFC-e');
    }

    #[Test]
    public function product_pendencies_are_counted_and_link_to_exactly_those_products(): void
    {
        $this->fiscal();
        $ok = $this->product();
        $noNcm = $this->product(['name' => 'Bala sem NCM', 'ncm' => null]);
        $shortNcm = $this->product(['name' => 'Feijão NCM curto', 'ncm' => '7133319']);
        $noPrice = $this->product(['name' => 'Brinde sem preço', 'amount' => 0, 'total_amount' => 0]);
        $noStock = $this->product(['name' => 'Café zerado', 'quantity' => 0]);
        $this->product(['name' => 'Inativo sem NCM', 'ncm' => null, 'active' => false]);
        $this->product(['name' => 'De outra loja', 'ncm' => null], Company::factory()->create());

        $sections = app(OpeningChecklist::class)->sections($this->company);
        $ncm = collect($sections['Produtos'])->firstWhere('key', ProductPendency::NO_NCM);

        // Com a NFC-e ligada, produto sem NCM trava a venda.
        $this->assertSame('todo', $ncm['status']);
        $this->assertStringStartsWith('2 produtos sem NCM', $ncm['detail']);
        $this->assertStringContainsString('filters', $ncm['url']);
        $this->assertSame('todo', $this->statuses()[ProductPendency::NO_PRICE]);
        $this->assertSame('todo', $this->statuses()[ProductPendency::NO_STOCK]);

        Livewire::test(ListProducts::class)
            ->filterTable('pendencia', ProductPendency::NO_NCM)
            ->assertCanSeeTableRecords([$noNcm, $shortNcm])
            ->assertCanNotSeeTableRecords([$ok, $noPrice, $noStock]);

        Livewire::test(ListProducts::class)
            ->filterTable('pendencia', ProductPendency::NO_PRICE)
            ->assertCanSeeTableRecords([$noPrice])
            ->assertCanNotSeeTableRecords([$ok, $noNcm]);
    }

    #[Test]
    public function weighed_products_need_a_scale_code_only_when_the_scale_is_on(): void
    {
        $this->product(['name' => 'Banana', 'unit_type' => Product::KG]);
        $this->assertArrayNotHasKey(ProductPendency::WEIGHED_WITHOUT_SCALE_CODE, $this->statuses());

        $this->company->update(['retail_settings' => array_merge((array) $this->company->retail_settings, ['scale_enabled' => true])]);

        $this->assertSame('warn', $this->statuses()[ProductPendency::WEIGHED_WITHOUT_SCALE_CODE]);
    }

    #[Test]
    public function a_store_with_everything_in_place_is_ready_to_open(): void
    {
        $this->product();
        $this->fiscal();
        $this->note(CompanyFiscalSetting::ENV_HOMOLOGATION, 1);
        $this->company->update(['retail_settings' => array_merge((array) $this->company->retail_settings, [
            'pix_key' => 'mercadinho@exemplo.com.br', 'pix_merchant_name' => 'Mercadinho', 'pix_merchant_city' => 'Cabo Frio',
        ])]);

        $this->assertSame(['todo' => 0, 'warn' => 0], app(OpeningChecklist::class)->summary($this->company->fresh()));
        $this->assertNull(ChecklistPage::getNavigationBadge());
        $this->get(ChecklistPage::getUrl())->assertOk()->assertSee('Pronto para abrir');
    }

    #[Test]
    public function homologation_without_a_test_note_is_pending(): void
    {
        $this->product();
        $this->fiscal(['environment' => CompanyFiscalSetting::ENV_HOMOLOGATION, 'csc_environment' => CompanyFiscalSetting::ENV_HOMOLOGATION]);
        $this->note(CompanyFiscalSetting::ENV_HOMOLOGATION, 1, FiscalDocument::STATUS_REJECTED);

        $statuses = $this->statuses();

        $this->assertSame('ok', $statuses['nfce_config']);
        $this->assertSame('todo', $statuses['nfce_test']);
        $this->assertSame('todo', $statuses['nfce_production']);
    }

    #[Test]
    public function the_csc_of_one_environment_does_not_count_for_the_other(): void
    {
        $settings = $this->fiscal(['csc_environment' => CompanyFiscalSetting::ENV_HOMOLOGATION]);

        $this->assertFalse($settings->isReady());
        $this->assertStringContainsString('CSC de produção', implode(' ', $settings->missingRequirements()));

        // Cadastro antigo, sem saber de qual ambiente é o CSC: não bloqueia.
        $settings->update(['csc_environment' => null]);
        $this->assertTrue($settings->fresh()->isReady());
    }

    #[Test]
    public function switching_to_production_needs_the_production_csc_and_restarts_numbering(): void
    {
        $this->fiscal(['environment' => CompanyFiscalSetting::ENV_HOMOLOGATION, 'csc_environment' => CompanyFiscalSetting::ENV_HOMOLOGATION, 'nfce_next_number' => 6]);
        foreach (range(1, 5) as $number) {
            $this->note(CompanyFiscalSetting::ENV_HOMOLOGATION, $number);
        }

        // Troca o ambiente sem informar o CSC novo: salva, mas não liga.
        Livewire::test(NfceSettings::class)
            ->fillForm(['environment' => CompanyFiscalSetting::ENV_PRODUCTION, 'nfce_enabled' => true])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('Configuração salva, mas a NFC-e continua desligada');

        $settings = CompanyFiscalSetting::where('company_id', $this->company->id)->sole();
        $this->assertFalse($settings->nfce_enabled);
        $this->assertSame(1, $settings->nfce_next_number);

        // Com o CSC de produção, liga.
        Livewire::test(NfceSettings::class)
            ->fillForm(['nfce_enabled' => true])
            ->set('data.csc', 'CSCPRODUCAO123456')
            ->call('save')
            ->assertNotified('NFC-e ativada');

        $settings->refresh();
        $this->assertTrue($settings->nfce_enabled);
        $this->assertSame(CompanyFiscalSetting::ENV_PRODUCTION, $settings->csc_environment);
        $this->assertSame('CSCPRODUCAO123456', $settings->csc);
        $this->assertSame(1, $settings->nfce_next_number);
    }

    #[Test]
    public function numbering_follows_the_last_note_of_the_environment_unless_typed_in(): void
    {
        $this->fiscal(['environment' => CompanyFiscalSetting::ENV_PRODUCTION, 'nfce_next_number' => 41]);
        $this->note(CompanyFiscalSetting::ENV_PRODUCTION, 40);
        $this->note(CompanyFiscalSetting::ENV_HOMOLOGATION, 3);

        // Para homologação: segue da última nota de teste.
        Livewire::test(NfceSettings::class)
            ->fillForm(['environment' => CompanyFiscalSetting::ENV_HOMOLOGATION])
            ->set('data.csc', 'CSCHOMOLOG1234567')
            ->call('save')
            ->assertNotified('Ambiente trocado');
        $this->assertSame(4, CompanyFiscalSetting::where('company_id', $this->company->id)->value('nfce_next_number'));

        // De volta para produção, com o número digitado (vindo do sistema antigo): fica o digitado.
        Livewire::test(NfceSettings::class)
            ->fillForm(['environment' => CompanyFiscalSetting::ENV_PRODUCTION, 'nfce_next_number' => 900])
            ->call('save');
        $this->assertSame(900, CompanyFiscalSetting::where('company_id', $this->company->id)->value('nfce_next_number'));
    }

    #[Test]
    public function the_checklist_is_only_for_retail_stores(): void
    {
        $restaurant = Company::factory()->create();
        $this->user->companies()->attach($restaurant->id);
        Filament::setTenant($restaurant);

        $this->assertFalse(ChecklistPage::canAccess());
    }
}
