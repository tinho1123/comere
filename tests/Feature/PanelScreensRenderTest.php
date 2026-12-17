<?php

namespace Tests\Feature;

use App\Filament\Admin\Pages\OrdersKanbanPanel;
use App\Filament\Admin\Pages\PointOfSale;
use App\Models\Company;
use App\Models\User;
use App\Support\Permission;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Abre todas as telas do painel com debug ligado, como no ambiente de
 * desenvolvimento. Pega erro de renderização que só aparece em requisição de
 * verdade — ex.: o Livewire recusa componente com mais de um elemento na raiz.
 */
class PanelScreensRenderTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.debug' => true]);
    }

    public static function storeKinds(): array
    {
        return ['varejo' => [true], 'restaurante' => [false]];
    }

    #[Test]
    #[DataProvider('storeKinds')]
    public function every_screen_renders_for_the_owner(bool $retail): void
    {
        $this->company = Company::factory()->create(['retail_enabled' => $retail]);
        $owner = User::factory()->create();
        $owner->companies()->attach($this->company->id);
        $this->actingAs($owner);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);

        $classes = array_merge(array_column(Permission::screens(), 'class'), [PointOfSale::class]);
        $opened = 0;

        foreach ($classes as $class) {
            if (! $class::canAccess()) {
                continue;
            }

            $response = $this->get($class::getUrl());
            $this->assertSame(200, $response->getStatusCode(), "{$class} não abriu: ".($response->exception?->getMessage() ?? ''));
            $opened++;
        }

        $this->assertGreaterThan(15, $opened);
    }

    #[Test]
    public function the_orders_board_script_does_not_break_the_page_root(): void
    {
        $html = file_get_contents(resource_path('views/filament/admin/pages/orders-kanban-panel.blade.php'));
        preg_match('/<script[^>]*>(.*?)<\/script>/s', $html, $script);

        // Dentro do <script>, "</div>" em string fecha o script para o parser de HTML;
        // o certo é "<\/div>". (Era o que fazia o Livewire ver duas raízes.)
        $this->assertDoesNotMatchRegularExpression('/<\/[a-z]/i', $script[1]);
        $this->assertTrue(class_exists(OrdersKanbanPanel::class));
    }
}
