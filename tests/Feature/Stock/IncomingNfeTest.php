<?php

namespace Tests\Feature\Stock;

use App\Filament\Admin\Resources\IncomingNfeResource\Pages\ListIncomingNfes;
use App\Filament\Admin\Resources\PurchaseInvoiceResource;
use App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages\ListPurchaseInvoices;
use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\IncomingNfe;
use App\Models\PurchaseInvoice;
use App\Models\User;
use App\Services\Fiscal\IncomingNfeService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use NFePHP\Common\Soap\SoapInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeSefaz;
use Tests\TestCase;

class IncomingNfeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $user;

    private FakeSefaz $sefaz;

    private IncomingNfeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->user = User::factory()->create();
        $this->user->companies()->attach($this->company->id);

        $this->sefaz = new FakeSefaz;
        $this->app->instance(SoapInterface::class, $this->sefaz);
        $this->service = app(IncomingNfeService::class);
    }

    private function configure(): CompanyFiscalSetting
    {
        return CompanyFiscalSetting::create([
            'company_id' => $this->company->id,
            'environment' => CompanyFiscalSetting::ENV_HOMOLOGATION,
            'cnpj' => '98765432000110',
            'legal_name' => 'Mercadinho Teste LTDA',
            'state' => 'RJ',
            'certificate' => base64_encode(file_get_contents(base_path('tests/Fixtures/nfce/certificado-teste.pfx'))),
            'certificate_password' => 'teste123',
            'certificate_cnpj' => '98765432000110',
            'certificate_valid_until' => now()->addYears(5),
        ]);
    }

    /** Chave válida (DV conferido) a partir de 43 dígitos. */
    private static function key(string $first43): string
    {
        $sum = 0;
        $weight = 2;
        for ($i = 42; $i >= 0; $i--) {
            $sum += (int) $first43[$i] * $weight;
            $weight = $weight === 9 ? 2 : $weight + 1;
        }
        $dv = 11 - ($sum % 11);

        return $first43.($dv >= 10 ? 0 : $dv);
    }

    /** NF-e de compra (nfeProc) publicada na SEFAZ simulada; devolve a chave. */
    private function publish(int $number = 12345): string
    {
        $key = self::key('3326121234567800019555001'.str_pad((string) $number, 9, '0', STR_PAD_LEFT).'112345678');
        $xml = file_get_contents(base_path('tests/Fixtures/nfe/entrada.xml'));
        $xml = str_replace('33261212345678000195550010000123451123456780', $key, $xml);
        $xml = preg_replace('/<nNF>\d+<\/nNF>/', "<nNF>{$number}</nNF>", $xml);
        $this->sefaz->dfeDocs[$key] = $xml;

        return $key;
    }

    #[Test]
    public function validates_the_access_key_before_asking_sefaz(): void
    {
        $this->configure();
        $valid = $this->publish();

        foreach ([
            '123' => 'chave de acesso (44 números)',
            substr($valid, 0, 43).(((int) $valid[43] + 1) % 10) => 'dígito final',
            self::key('3326129876543200011065001000000001190000000') => 'NFC-e',
        ] as $raw => $expected) {
            try {
                $this->service->requestByKey($this->company, $this->user, (string) $raw);
                $this->fail("Deveria recusar {$raw}");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($expected, collect($e->errors())->flatten()->first());
            }
        }

        $this->assertSame([], $this->sefaz->requests);
    }

    #[Test]
    public function requires_the_certificate(): void
    {
        $this->expectException(ValidationException::class);

        $this->service->requestByKey($this->company, $this->user, $this->publish());
    }

    #[Test]
    public function barcode_registers_ciencia_and_imports_when_sefaz_releases_the_xml(): void
    {
        $this->configure();
        $key = $this->publish();

        // Chave formatada como no DANFE (com espaços)
        $result = $this->service->requestByKey($this->company, $this->user, trim(chunk_split($key, 4, ' ')));

        $this->assertNull($result['invoice']);
        $incoming = $result['incoming'];
        $this->assertSame(IncomingNfe::STATUS_PENDING, $incoming->status);
        $this->assertNotNull($incoming->manifested_at);
        $this->assertContains($key, $this->sefaz->manifested);
        // Notas de compra são consultadas sempre em produção, mesmo com a NFC-e em homologação.
        $this->assertStringContainsString('<tpAmb>1</tpAmb>', $this->sefaz->lastRequestContaining('<distDFeInt'));

        $this->travel(4)->minutes();
        $this->artisan('fiscal:fetch-incoming')->assertSuccessful();

        $incoming->refresh();
        $this->assertSame(IncomingNfe::STATUS_IMPORTED, $incoming->status);
        $invoice = PurchaseInvoice::where('company_id', $this->company->id)->where('access_key', $key)->firstOrFail();
        $this->assertSame($invoice->id, $incoming->purchase_invoice_id);
        $this->assertSame(PurchaseInvoice::STATUS_DRAFT, $invoice->status);
        $this->assertGreaterThan(0, $invoice->items()->count());
    }

    #[Test]
    public function already_released_note_goes_straight_to_conference(): void
    {
        $this->configure();
        $key = $this->publish();
        $this->sefaz->manifested[] = $key;

        $result = $this->service->requestByKey($this->company, $this->user, $key);

        $this->assertNotNull($result['invoice']);
        $this->assertSame($key, $result['invoice']->access_key);

        // Bipar de novo: continua a mesma conferência, sem nova consulta.
        $requests = count($this->sefaz->requests);
        $again = $this->service->requestByKey($this->company, $this->user, $key);
        $this->assertSame($result['invoice']->id, $again['invoice']->id);
        $this->assertCount($requests, $this->sefaz->requests);
    }

    #[Test]
    public function confirmed_note_is_refused(): void
    {
        $this->configure();
        $key = $this->publish();
        $this->sefaz->manifested[] = $key;
        $invoice = $this->service->requestByKey($this->company, $this->user, $key)['invoice'];
        $invoice->update(['status' => PurchaseInvoice::STATUS_CONFIRMED, 'confirmed_at' => now()]);

        $this->expectException(ValidationException::class);
        $this->service->requestByKey($this->company, $this->user, $key);
    }

    #[Test]
    public function note_of_another_cnpj_is_unavailable(): void
    {
        $this->configure();

        $result = $this->service->requestByKey($this->company, $this->user, self::key('3326121111111100019155001000000777112345678'));

        $this->assertSame(IncomingNfe::STATUS_UNAVAILABLE, $result['incoming']->status);
        $this->assertStringContainsString('não foi emitida para o CNPJ', $result['incoming']->message);
    }

    #[Test]
    public function blocked_by_sefaz_waits_one_hour(): void
    {
        $this->configure();
        $this->sefaz->dfeMode = 'blocked';

        $incoming = $this->service->requestByKey($this->company, $this->user, $this->publish())['incoming'];

        $this->assertSame(IncomingNfe::STATUS_PENDING, $incoming->status);
        $this->assertTrue($incoming->next_attempt_at->gt(now()->addMinutes(55)));
    }

    #[Test]
    public function gives_up_after_48_hours_suggesting_the_xml(): void
    {
        $this->configure();
        $this->sefaz->releaseAfterQueries = 1000;
        $incoming = $this->service->requestByKey($this->company, $this->user, $this->publish())['incoming'];

        $this->travel(49)->hours();
        $this->service->retryPending();

        $this->assertSame(IncomingNfe::STATUS_UNAVAILABLE, $incoming->fresh()->status);
        $this->assertStringContainsString('XML', $incoming->fresh()->message);
    }

    #[Test]
    public function sync_lists_notes_issued_to_the_store_and_respects_the_one_hour_rule(): void
    {
        $settings = $this->configure();
        $this->publish(100);
        $this->publish(101);

        $result = $this->service->sync($this->company);

        $this->assertSame(2, $result['found']);
        $notes = IncomingNfe::where('company_id', $this->company->id)->orderBy('number')->get();
        $this->assertSame([100, 101], $notes->pluck('number')->all());
        $this->assertSame(IncomingNfe::STATUS_SUMMARY, $notes[0]->status);
        $this->assertSame('DISTRIBUIDORA REGIAO DOS LAGOS LTDA', $notes[0]->issuer_name);
        $this->assertSame(2, (int) $settings->fresh()->dfe_last_nsu);
        $this->assertTrue($settings->fresh()->dfe_next_sync_at->isFuture());

        $requests = count($this->sefaz->requests);
        $again = $this->service->sync($this->company);
        $this->assertStringContainsString('só permite nova busca', $again['message']);
        $this->assertCount($requests, $this->sefaz->requests);
    }

    #[Test]
    public function danfe_action_opens_the_conference_screen(): void
    {
        $this->configure();
        $key = $this->publish();
        $this->sefaz->manifested[] = $key;

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        Livewire::test(ListPurchaseInvoices::class)
            ->callAction('scan_danfe', ['access_key' => $key])
            ->assertHasNoActionErrors()
            ->assertRedirect(PurchaseInvoiceResource::getUrl('edit', ['record' => PurchaseInvoice::firstOrFail()]));
    }

    #[Test]
    public function notes_to_receive_list_is_per_store_and_imports_a_summary(): void
    {
        $this->configure();
        $this->publish(100);
        $this->service->sync($this->company);
        $note = IncomingNfe::firstOrFail();

        $other = Company::factory()->create();
        $foreign = IncomingNfe::create(['company_id' => $other->id, 'access_key' => self::key('3326121111111100019155001000000777112345678'), 'status' => IncomingNfe::STATUS_SUMMARY]);

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        // Importar: registra a ciência; o XML sai na consulta seguinte.
        Livewire::test(ListIncomingNfes::class)
            ->assertCanSeeTableRecords([$note])
            ->assertCanNotSeeTableRecords([$foreign])
            ->callTableAction('fetch', $note);

        $this->assertSame(IncomingNfe::STATUS_PENDING, $note->fresh()->status);

        Livewire::test(ListIncomingNfes::class)->callTableAction('fetch', $note->fresh());

        $this->assertSame(IncomingNfe::STATUS_IMPORTED, $note->fresh()->status);
    }
}
