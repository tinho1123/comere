<?php

namespace Tests\Feature\Fiscal;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Resources\FiscalDocumentResource;
use App\Filament\Admin\Resources\ProductResource;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Models\StoreRole;
use App\Models\User;
use App\Services\Fiscal\FiscalAlerts;
use App\Services\PushNotificationService;
use App\Support\Permission;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FiscalAlertsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    /** @var array<int, array{company: int, title: string, body: string}> */
    private array $pushes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->owner = User::factory()->create();
        $this->owner->companies()->attach($this->company->id);

        $push = Mockery::mock(PushNotificationService::class);
        $push->shouldReceive('notifyCompany')->andReturnUsing(function (int $company, string $title, string $body) {
            $this->pushes[] = compact('company', 'title', 'body');
        });
        $this->app->instance(PushNotificationService::class, $push);
    }

    private function note(string $status, int $hoursAgo, ?Company $company = null, int $number = 1): FiscalDocument
    {
        return FiscalDocument::create([
            'company_id' => ($company ?? $this->company)->id, 'model' => '65', 'environment' => 1,
            'series' => 1, 'number' => $number, 'status' => $status, 'total_amount' => 10,
            'issued_at' => now()->subHours($hoursAgo)->subMinute(),
        ]);
    }

    private function inPanel(User $user): void
    {
        $this->flushSession();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    #[Test]
    public function each_note_gets_the_stage_its_age_deserves(): void
    {
        $alerts = app(FiscalAlerts::class);

        $this->assertSame(0, $alerts->stageOf($this->note(FiscalDocument::STATUS_CONTINGENCY, 0)));
        $this->assertSame(FiscalAlerts::ATTENTION, $alerts->stageOf($this->note(FiscalDocument::STATUS_CONTINGENCY, 1, number: 2)));
        $this->assertSame(FiscalAlerts::ATTENTION, $alerts->stageOf($this->note(FiscalDocument::STATUS_PENDING, 5, number: 3)));
        $this->assertSame(FiscalAlerts::NEAR_DEADLINE, $alerts->stageOf($this->note(FiscalDocument::STATUS_CONTINGENCY, 20, number: 4)));
        $this->assertSame(FiscalAlerts::OVERDUE, $alerts->stageOf($this->note(FiscalDocument::STATUS_CONTINGENCY, 24, number: 5)));
        $this->assertSame(FiscalAlerts::ATTENTION, $alerts->stageOf($this->note(FiscalDocument::STATUS_REJECTED, 0, number: 6)));
        $this->assertSame(0, $alerts->stageOf($this->note(FiscalDocument::STATUS_AUTHORIZED, 48, number: 7)));
    }

    #[Test]
    public function the_summary_says_what_is_wrong_and_how_urgent(): void
    {
        $alerts = app(FiscalAlerts::class);
        $this->assertNull($alerts->summary($this->company));

        // Recém-emitida em contingência: o sistema ainda vai transmitir sozinho.
        $this->note(FiscalDocument::STATUS_CONTINGENCY, 0);
        $this->assertNull($alerts->summary($this->company));

        $this->note(FiscalDocument::STATUS_CONTINGENCY, 5, number: 2);
        $this->note(FiscalDocument::STATUS_REJECTED, 0, number: 3);
        $summary = $alerts->summary($this->company);

        $this->assertSame(FiscalAlerts::ATTENTION, $summary['stage']);
        $this->assertSame('2 NFC-e precisam de atenção: 1 sem transmitir à SEFAZ (a mais antiga há 5 h) e 1 rejeitada.', $summary['title']);

        $this->note(FiscalDocument::STATUS_CONTINGENCY, 25, number: 4);
        $summary = $alerts->summary($this->company);
        $this->assertSame(FiscalAlerts::OVERDUE, $summary['stage']);
        $this->assertStringContainsString('Passou o prazo de 24 h', $summary['detail']);

        // Notas de outra loja não entram.
        $this->note(FiscalDocument::STATUS_REJECTED, 0, Company::factory()->create(), number: 9);
        $this->assertSame(3, $alerts->problems($this->company)->count());
    }

    #[Test]
    public function each_alert_is_pushed_once_and_again_only_when_it_gets_worse(): void
    {
        $alerts = app(FiscalAlerts::class);
        $note = $this->note(FiscalDocument::STATUS_CONTINGENCY, 2);
        $other = Company::factory()->create();
        $this->note(FiscalDocument::STATUS_REJECTED, 0, $other, number: 5);

        $this->assertSame(2, $alerts->notifyAll());
        $this->assertCount(2, $this->pushes);
        $this->assertSame([$this->company->id, $other->id], array_column($this->pushes, 'company'));
        $this->assertSame(FiscalAlerts::ATTENTION, $note->fresh()->alert_stage);

        // Nada mudou: não repete.
        $this->artisan('fiscal:alert')->assertSuccessful();
        $this->assertCount(2, $this->pushes);

        // Chegou perto do prazo: avisa de novo, só esta loja.
        $this->travel(19)->hours();
        $alerts->notifyAll();
        $this->assertCount(3, $this->pushes);
        $this->assertSame($this->company->id, $this->pushes[2]['company']);
        $this->assertSame(FiscalAlerts::NEAR_DEADLINE, $note->fresh()->alert_stage);

        // Transmitida: some dos avisos.
        $note->update(['status' => FiscalDocument::STATUS_AUTHORIZED]);
        $this->travel(10)->hours();
        $alerts->notifyAll();
        $this->assertCount(3, $this->pushes);
        $this->assertNull($alerts->summary($this->company));
    }

    #[Test]
    public function the_banner_shows_to_whoever_sees_invoices_on_every_screen_except_the_register(): void
    {
        $this->note(FiscalDocument::STATUS_CONTINGENCY, 21);

        $this->inPanel($this->owner);
        $this->get(Dashboard::getUrl())->assertOk()
            ->assertSee('data-fiscal-alert="'.FiscalAlerts::NEAR_DEADLINE.'"', false)
            ->assertSee('Faltam menos de 4 h');
        $this->get(ProductResource::getUrl())->assertOk()->assertSee('NFC-e precisa de atenção');
        $this->get(PointOfSale::getUrl())->assertOk()->assertDontSee('data-fiscal-alert', false);

        // Quem não vê notas fiscais não recebe a faixa.
        $role = StoreRole::create(['company_id' => $this->company->id, 'name' => 'Repositor']);
        $role->syncPermissions([Permission::screen(ProductResource::class)]);
        $stock = User::factory()->create();
        $this->company->users()->attach($stock->id, ['is_owner' => false, 'store_role_id' => $role->id]);
        $this->inPanel($stock);
        $this->get(ProductResource::getUrl())->assertOk()->assertDontSee('data-fiscal-alert', false);

        // Com a nota transmitida, a faixa some.
        FiscalDocument::query()->update(['status' => FiscalDocument::STATUS_AUTHORIZED]);
        $this->inPanel($this->owner);
        $this->get(FiscalDocumentResource::getUrl())->assertOk()->assertDontSee('data-fiscal-alert', false);
    }

    #[Test]
    public function the_banner_does_not_need_the_push_service(): void
    {
        // O serviço de push quebra em servidor sem GMP/BCMath; a faixa não pode depender dele.
        $this->app->bind(PushNotificationService::class, fn () => throw new \RuntimeException('push construído na faixa'));
        $this->note(FiscalDocument::STATUS_REJECTED, 0);

        $this->inPanel($this->owner);
        $this->get(ProductResource::getUrl())->assertOk()->assertSee('data-fiscal-alert', false);

        // A rotina segue mesmo com o push quebrado (registra no log).
        $this->artisan('fiscal:alert')->assertSuccessful();
        $this->assertSame(FiscalAlerts::ATTENTION, FiscalDocument::sole()->alert_stage);
    }

    #[Test]
    public function the_check_runs_every_fifteen_minutes(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'fiscal:alert'));

        $this->assertCount(1, $events);
        $this->assertSame('*/15 * * * *', $events->first()->expression);
    }
}
