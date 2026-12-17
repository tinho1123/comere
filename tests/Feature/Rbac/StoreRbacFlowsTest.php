<?php

namespace Tests\Feature\Rbac;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\OrdersKanbanPanel;
use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Pages\SalesReportByPaymentMethod;
use App\Filament\Admin\Resources\OrderResource;
use App\Filament\Admin\Resources\ProductResource;
use App\Filament\Admin\Resources\StoreRoleResource\Pages\ListStoreRoles;
use App\Filament\Admin\Resources\TableResource;
use App\Filament\Admin\Resources\UserResource;
use App\Filament\Admin\Resources\UserResource\Pages\ListUsers;
use App\Models\Company;
use App\Models\StoreRole;
use App\Models\Table;
use App\Models\User;
use App\Services\Retail\ManagerApproval;
use App\Support\Permission;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Fluxos do RBAC que o StoreRbacTest não cobre: todas as telas, uma a uma;
 * as rotas fora do painel; as ações da tela Funcionários; apagar perfil; a
 * migração de quem já estava na loja; o "Sair" do caixa.
 */
class StoreRbacFlowsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create(['retail_enabled' => true]);
        $this->owner = User::factory()->create(['name' => 'Dona Maria']);
        $this->owner->companies()->attach($this->company->id);
    }

    private function role(string $name, array $permissions): StoreRole
    {
        $role = StoreRole::create(['company_id' => $this->company->id, 'name' => $name]);
        $role->syncPermissions($permissions);

        return $role;
    }

    private function employee(StoreRole $role, string $name = 'Funcionário'): User
    {
        $user = User::factory()->create(['name' => $name]);
        $this->company->users()->attach($user->id, ['is_owner' => false, 'store_role_id' => $role->id]);

        return $user;
    }

    private function inPanel(User $user): void
    {
        // Vários usuários no mesmo teste: sessão limpa a cada troca (o AuthenticateSession
        // desloga quem chega com o carimbo de senha de outro usuário).
        $this->flushSession();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    #[Test]
    public function every_screen_opens_only_for_a_role_that_has_it(): void
    {
        // Como em produção. Com debug ligado, o Livewire derruba o Painel de Pedidos por um
        // aviso de "mais de um elemento na raiz" (bug antigo dessa tela, fora do RBAC).
        config(['app.debug' => false]);
        $checked = [];

        foreach (Permission::screens() as $permission => $screen) {
            $class = $screen['class'];

            $this->inPanel($this->owner);
            $url = $class::getUrl();
            // Tela que nem o dono abre nesta loja (regra própria dela): não há o que comparar.
            if (! $class::canAccess()) {
                continue;
            }

            $with = $this->employee($this->role('Só '.$screen['label'], [$permission]), 'Com');
            $without = $this->employee($this->role('Sem '.$screen['label'], array_values(array_diff(Permission::panel(), [$permission]))), 'Sem');

            $this->inPanel($with);
            $this->assertTrue($class::canAccess(), "{$class}: quem tem a tela deveria abrir.");
            $this->get($url)->assertOk();

            $this->inPanel($without);
            $this->assertFalse($class::canAccess(), "{$class}: quem não tem a tela não deveria abrir.");
            $response = $this->get($url);
            // O Dashboard é a porta do painel: quem não tem vai para a primeira tela que pode abrir.
            $class === Dashboard::class
                ? $response->assertRedirect()
                : $this->assertSame(403, $response->getStatusCode(), "{$class} respondeu {$response->getStatusCode()} para quem não tem a tela.");

            $checked[] = $class;
        }

        // A conferência tem de ter passado por quase todas as telas, não por meia dúzia.
        $this->assertGreaterThan(25, count($checked));
    }

    #[Test]
    public function routes_outside_the_panel_follow_the_matching_screen(): void
    {
        $table = Table::forceCreate(['uuid' => (string) Str::uuid(), 'company_id' => $this->company->id, 'name' => 'Mesa 1', 'seats' => 4, 'is_active' => true]);
        $uuid = $this->company->uuid;

        $routes = [
            OrderResource::class => [
                route('admin.pending-orders.count', ['company' => $uuid]),
                route('admin.pending-orders.marketplace', ['company' => $uuid]),
                route('admin.pending-orders.mesa', ['company' => $uuid]),
                route('admin.order.chat.unread-count', ['company' => $uuid]),
            ],
            OrdersKanbanPanel::class => [route('admin.orders-kanban.data', ['company' => $uuid])],
            ProductResource::class => [route('admin.products.menu', $uuid)],
            SalesReportByPaymentMethod::class => [route('admin.sales-report.export', $uuid)],
            TableResource::class => [route('table.qr-image', $table->uuid)],
        ];

        $cashier = $this->employee($this->role('Caixa', [Permission::POS_USE]), 'Caixa');

        foreach ($routes as $screen => $urls) {
            $allowed = $this->employee($this->role('Só '.class_basename($screen), [Permission::screen($screen)]), 'Com');

            foreach ($urls as $url) {
                $this->actingAs($cashier)->get($url)->assertForbidden();
                $this->assertNotSame(403, $this->actingAs($allowed)->get($url)->baseResponse->getStatusCode(), "{$url} deveria abrir para quem tem {$screen}.");
                $this->assertNotSame(403, $this->actingAs($this->owner)->get($url)->baseResponse->getStatusCode(), "{$url} deveria abrir para o dono.");
            }
        }
    }

    #[Test]
    public function the_employees_screen_changes_access_and_removes_people(): void
    {
        $caixa = $this->role('Caixa', [Permission::POS_USE]);
        $gerente = $this->role('Gerente', [Permission::POS_USE, Permission::screen(ProductResource::class)]);
        $joana = $this->employee($caixa, 'Joana');
        $this->inPanel($this->owner);

        Livewire::test(ListUsers::class)
            ->assertCanSeeTableRecords([$this->owner, $joana])
            ->assertTableActionHidden('access', $this->owner)
            ->callTableAction('access', $joana, data: ['is_owner' => false, 'store_role_id' => $gerente->id])
            ->assertNotified('Acesso atualizado');
        $this->assertSame($gerente->id, $joana->fresh()->storeRoleIn($this->company)->id);

        // Passou a ser dona, pela mesma ação.
        Livewire::test(ListUsers::class)->callTableAction('access', $joana, data: ['is_owner' => true]);
        $this->assertTrue($joana->fresh()->isOwnerOf($this->company));

        // Agora há duas donas: dá para tirar a Maria (feito pela Joana).
        $this->inPanel($joana->fresh());
        Livewire::test(ListUsers::class)->callTableAction('remove', $this->owner)->assertNotified('Removido da loja');
        $this->assertFalse($this->company->users()->whereKey($this->owner->id)->exists());
    }

    #[Test]
    public function a_refused_change_is_shown_and_nothing_changes(): void
    {
        $gerente = $this->role('Gerente', [Permission::screen(UserResource::class)]);
        $manager = $this->employee($gerente, 'Gerente');
        $other = $this->employee($this->role('Caixa', [Permission::POS_USE]), 'Joana');
        $this->inPanel($manager);

        // Gerente tenta mexer na dona: aviso na tela, nada muda.
        Livewire::test(ListUsers::class)
            ->callTableAction('access', $this->owner, data: ['is_owner' => false, 'store_role_id' => $gerente->id])
            ->assertNotified('Não foi possível');
        $this->assertTrue($this->owner->fresh()->isOwnerOf($this->company));

        Livewire::test(ListUsers::class)->callTableAction('remove', $this->owner)->assertNotified('Não foi possível');
        $this->assertTrue($this->company->users()->whereKey($this->owner->id)->exists());

        // Em funcionário comum, pode.
        Livewire::test(ListUsers::class)->callTableAction('remove', $other)->assertNotified('Removido da loja');
        $this->assertFalse($this->company->users()->whereKey($other->id)->exists());

        // A lista só mostra gente desta loja.
        $stranger = User::factory()->create();
        Company::factory()->create()->users()->attach($stranger->id);
        Livewire::test(ListUsers::class)->assertCanNotSeeTableRecords([$stranger]);
    }

    #[Test]
    public function a_role_in_use_cannot_be_deleted(): void
    {
        $used = $this->role('Caixa', [Permission::POS_USE]);
        $unused = $this->role('Temporário', [Permission::POS_USE]);
        $this->employee($used);
        $this->inPanel($this->owner);

        Livewire::test(ListStoreRoles::class)
            ->callTableAction(DeleteAction::class, $used)
            ->assertNotified('Perfil em uso');
        $this->assertModelExists($used);

        Livewire::test(ListStoreRoles::class)->callTableAction(DeleteAction::class, $unused);
        $this->assertModelMissing($unused);

        // Perfil de outra loja não aparece.
        $foreign = StoreRole::create(['company_id' => $this->company->id, 'name' => 'De fora']);
        $foreign->forceFill(['company_id' => Company::factory()->create()->id])->saveQuietly();
        Livewire::test(ListStoreRoles::class)->assertCanNotSeeTableRecords([$foreign]);
    }

    #[Test]
    public function each_register_action_is_authorized_only_by_who_has_it(): void
    {
        $cashier = $this->employee($this->role('Caixa', [Permission::POS_USE]), 'Joana');
        $fiscal = $this->employee($this->role('Fiscal', [Permission::POS_USE, Permission::POS_CANCEL_ITEM]), 'Fiscal');
        app(ManagerApproval::class)->setPin($this->company, $fiscal, '2468');
        $url = route('admin.pos.manager', ['company' => $this->company->uuid]);

        // O fiscal autoriza cancelar item e a venda em andamento…
        foreach (['cancel_item', 'cancel_sale'] as $action) {
            $this->actingAs($cashier)->postJson($url, ['action' => $action, 'manager_pin' => '2468'])
                ->assertOk()->assertJsonPath('data.authorized_by', 'Fiscal');
        }

        // …mas não desconto.
        $this->actingAs($cashier)->postJson($url, ['action' => 'discount', 'manager_pin' => '2468'])
            ->assertUnprocessable()->assertJsonPath('errors.manager_pin.0', 'Fiscal não tem permissão para dar este desconto.');

        // Quem tem a permissão não precisa de senha.
        $this->actingAs($fiscal)->postJson($url, ['action' => 'cancel_item'])->assertOk()->assertJsonPath('data.authorized_by', 'Fiscal');

        // Ação desconhecida é recusada.
        $this->actingAs($cashier)->postJson($url, ['action' => 'abrir_gaveta', 'manager_pin' => '2468'])->assertUnprocessable();
    }

    #[Test]
    public function only_cashiers_leave_the_register_by_logging_out(): void
    {
        $cashier = $this->employee($this->role('Caixa', [Permission::POS_USE]), 'Joana');

        $this->inPanel($cashier);
        $this->get(PointOfSale::getUrl())->assertOk()->assertSee('exitLogout\\u0022:true', false);

        $this->inPanel($this->owner);
        $this->get(PointOfSale::getUrl())->assertOk()->assertSee('exitLogout\\u0022:false', false);
    }

    #[Test]
    public function the_migration_turns_everyone_already_in_a_store_into_its_owner(): void
    {
        $migration = require database_path('migrations/2026_12_16_200000_create_store_roles_rbac.php');
        $migration->down();

        $user = User::factory()->create();
        DB::table('companies_users')->insert(['company_id' => $this->company->id, 'user_id' => $user->id, 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertTrue($user->fresh()->isOwnerOf($this->company));
        $this->assertTrue($this->owner->fresh()->isOwnerOf($this->company));
        $this->assertSame(0, DB::table('companies_users')->where('is_owner', false)->count());
    }
}
