<?php

namespace Tests\Feature\Rbac;

use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\Login;
use App\Filament\Admin\Pages\NfceSettings;
use App\Filament\Admin\Pages\PointOfSale;
use App\Filament\Admin\Pages\PosPin;
use App\Filament\Admin\Resources\OrderResource;
use App\Filament\Admin\Resources\ProductResource;
use App\Filament\Admin\Resources\StoreRoleResource;
use App\Filament\Admin\Resources\StoreRoleResource\Pages\CreateStoreRole;
use App\Filament\Admin\Resources\StoreRoleResource\Pages\EditStoreRole;
use App\Filament\Admin\Resources\UserResource;
use App\Filament\Admin\Resources\UserResource\Pages\CreateUser;
use App\Filament\Concerns\RequiresPermission;
use App\Models\CashMovement;
use App\Models\Company;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\StoreRole;
use App\Models\User;
use App\Services\Retail\ManagerApproval;
use App\Services\StoreAccess;
use App\Support\Permission;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class StoreRbacTest extends TestCase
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
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->company);
    }

    private function pos(string $name, array $extra = []): string
    {
        return route('admin.pos.'.$name, array_merge(['company' => $this->company->uuid], $extra));
    }

    private function product(array $overrides = []): Product
    {
        return Product::forceCreate(array_merge([
            'company_id' => $this->company->id,
            'category_id' => ProductsCategories::firstOrCreate(['name' => 'Mercearia'])->id,
            'name' => 'Arroz 5kg', 'description' => '',
            'amount' => 100, 'discounts' => 0, 'total_amount' => 100, 'quantity' => 20, 'active' => true,
        ], $overrides));
    }

    private function cashierWithOpenRegister(): User
    {
        $cashier = $this->employee($this->role('Caixa', [Permission::POS_USE]), 'Joana Caixa');
        $this->actingAs($cashier)->postJson($this->pos('register.open'), ['opening_amount' => 100])->assertCreated();

        return $cashier;
    }

    #[Test]
    public function every_panel_screen_is_in_the_catalog_and_checks_its_permission(): void
    {
        $panel = Filament::getPanel('admin');
        $screens = array_diff(array_merge($panel->getPages(), $panel->getResources()), [Login::class, PointOfSale::class, PosPin::class]);

        $this->assertNotEmpty($screens);

        foreach ($screens as $class) {
            $this->assertContains(RequiresPermission::class, class_uses_recursive($class), "{$class} precisa de use RequiresPermission (RBAC).");
            $this->assertArrayHasKey(Permission::screen($class), Permission::screens(), "{$class} fora do catálogo de telas.");
        }

        $this->assertArrayHasKey(Permission::screen(StoreRoleResource::class), Permission::all());
        $this->assertArrayHasKey(Permission::POS_CANCEL_SALE, Permission::all());
    }

    #[Test]
    public function the_owner_sees_everything_and_a_link_without_role_is_an_owner(): void
    {
        $this->assertTrue($this->owner->isOwnerOf($this->company));
        $this->assertSame(array_keys(Permission::all()), $this->owner->permissionsIn($this->company));

        $this->inPanel($this->owner);
        $this->get(NfceSettings::getUrl())->assertOk();
        $this->get(StoreRoleResource::getUrl())->assertOk();
    }

    #[Test]
    public function an_employee_only_opens_the_screens_of_the_role(): void
    {
        $stock = $this->employee($this->role('Repositor', [Permission::screen(ProductResource::class)]));
        $this->inPanel($stock);

        $this->get(ProductResource::getUrl())->assertOk();
        $this->get(OrderResource::getUrl())->assertForbidden();
        $this->get(NfceSettings::getUrl())->assertForbidden();
        $this->get(StoreRoleResource::getUrl())->assertForbidden();
        $this->assertFalse(OrderResource::canAccess());

        // Sem Dashboard no perfil: o painel abre na primeira tela permitida.
        $this->get(Dashboard::getUrl())->assertRedirect(ProductResource::getUrl());

        // Rotas fora do painel seguem a mesma regra.
        $this->get(route('admin.sales-report.export', $this->company->uuid))->assertForbidden();
        $this->get(route('admin.products.menu', $this->company->uuid))->assertOk();
    }

    #[Test]
    public function a_cashier_goes_straight_to_the_register_and_cannot_open_the_panel(): void
    {
        $cashier = $this->employee($this->role('Caixa', [Permission::POS_USE]));
        $this->inPanel($cashier);

        $this->get(Dashboard::getUrl())->assertRedirect(PointOfSale::getUrl());
        $this->get(PointOfSale::getUrl())->assertOk();
        $this->get(ProductResource::getUrl())->assertForbidden();
    }

    #[Test]
    public function a_role_with_nothing_opens_nothing(): void
    {
        $nobody = $this->employee($this->role('Vazio', []), 'Sem acesso');
        $this->inPanel($nobody);

        $this->get(Dashboard::getUrl())->assertForbidden();
        $this->getJson($this->pos('state'))->assertForbidden();
    }

    #[Test]
    public function a_withdrawal_needs_the_pin_of_someone_allowed_and_records_who_authorized(): void
    {
        $cashier = $this->cashierWithOpenRegister();
        $supervisor = $this->employee($this->role('Fiscal de caixa', [Permission::POS_USE, Permission::POS_CANCEL_ITEM]), 'Fiscal');
        app(ManagerApproval::class)->setPin($this->company, $this->owner, '4321');
        app(ManagerApproval::class)->setPin($this->company, $supervisor, '5555');

        $withdraw = fn (?string $pin) => $this->actingAs($cashier)->postJson($this->pos('register.movement'), [
            'type' => CashMovement::TYPE_WITHDRAWAL, 'amount' => 30, 'reason' => 'Cofre', 'manager_pin' => $pin,
        ]);

        $withdraw(null)->assertUnprocessable()->assertJsonValidationErrors('manager_pin');
        $withdraw('0000')->assertUnprocessable()->assertJsonPath('errors.manager_pin.0', 'Senha incorreta.');
        // O fiscal tem senha, mas o perfil dele não faz sangria.
        $withdraw('5555')->assertUnprocessable()->assertJsonPath('errors.manager_pin.0', 'Fiscal não tem permissão para fazer sangria.');
        $this->assertSame(0, CashMovement::count());

        $withdraw('4321')->assertCreated();
        $movement = CashMovement::sole();
        $this->assertSame($cashier->id, $movement->user_id);
        $this->assertSame($this->owner->id, $movement->authorized_by_user_id);

        // Suprimento não pede senha.
        $this->actingAs($cashier)->postJson($this->pos('register.movement'), ['type' => CashMovement::TYPE_SUPPLY, 'amount' => 20])->assertCreated();
    }

    #[Test]
    public function wrong_pins_are_limited(): void
    {
        $cashier = $this->cashierWithOpenRegister();
        app(ManagerApproval::class)->setPin($this->company, $this->owner, '4321');

        foreach (range(1, 5) as $attempt) {
            $this->actingAs($cashier)->postJson($this->pos('manager'), ['action' => 'cancel_item', 'manager_pin' => '1111'])->assertUnprocessable();
        }

        $this->actingAs($cashier)->postJson($this->pos('manager'), ['action' => 'cancel_item', 'manager_pin' => '4321'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.manager_pin.0', fn ($m) => str_starts_with($m, 'Muitas tentativas erradas'));
    }

    #[Test]
    public function discounts_above_the_free_limit_and_cancellations_need_authorization(): void
    {
        $cashier = $this->cashierWithOpenRegister();
        app(ManagerApproval::class)->setPin($this->company, $this->owner, '4321');
        $this->company->update(['retail_settings' => array_merge((array) $this->company->retail_settings, ['max_discount_percent' => 10, 'free_discount_percent' => 2])]);
        $product = $this->product();

        $sale = fn (float $discount, ?string $pin = null) => $this->actingAs($cashier)->postJson($this->pos('sell'), [
            'items' => [['product' => $product->uuid, 'quantity' => 1]],
            'payments' => [['method' => 'cash']],
            'discount_amount' => $discount,
            'manager_pin' => $pin,
        ]);

        // Até 2% sai direto.
        $sale(2)->assertCreated();
        $this->assertNull(Order::latest('id')->first()->discount_authorized_by_user_id);

        // 5% pede senha; com a senha da dona, registra quem autorizou.
        $sale(5)->assertUnprocessable()->assertJsonValidationErrors('manager_pin');
        $sale(5, '4321')->assertCreated();
        $order = Order::latest('id')->first();
        $this->assertSame($this->owner->id, $order->discount_authorized_by_user_id);

        // A dona, que tem a permissão, dá desconto sem senha.
        $this->actingAs($this->owner)->postJson($this->pos('register.open'), ['opening_amount' => 0])->assertCreated();

        // Cancelar a venda finalizada também pede senha.
        $cancel = fn (?string $pin) => $this->actingAs($cashier)->postJson($this->pos('cancel'), ['number' => $order->id, 'reason' => 'Cliente desistiu', 'manager_pin' => $pin]);
        $cancel(null)->assertUnprocessable()->assertJsonValidationErrors('manager_pin');
        $cancel('4321')->assertOk();

        $order->refresh();
        $this->assertSame(Order::STATUS_CANCELLED, $order->status);
        $this->assertSame($cashier->id, $order->cancelled_by_user_id);
        $this->assertSame($this->owner->id, $order->cancel_authorized_by_user_id);
    }

    #[Test]
    public function the_register_tells_the_screen_what_needs_a_pin(): void
    {
        $cashier = $this->cashierWithOpenRegister();

        $operator = $this->actingAs($cashier)->getJson($this->pos('state'))->assertOk()->json('data.operator');
        $this->assertFalse($operator['can'][Permission::POS_CANCEL_SALE]);
        // Ninguém tem senha ainda: o caixa avisa em vez de pedir senha à toa.
        $this->assertFalse($operator['authorizable'][Permission::POS_CANCEL_SALE]);
        $this->assertTrue($operator['blind']);

        app(ManagerApproval::class)->setPin($this->company, $this->owner, '4321');
        $operator = $this->actingAs($cashier)->getJson($this->pos('state'))->json('data.operator');
        $this->assertTrue($operator['authorizable'][Permission::POS_CANCEL_SALE]);

        $this->actingAs($cashier)->postJson($this->pos('manager'), ['action' => 'cancel_item', 'manager_pin' => '4321'])
            ->assertOk()->assertJsonPath('data.authorized_by', 'Dona Maria');
    }

    #[Test]
    public function without_permission_to_see_totals_the_closing_is_blind(): void
    {
        $cashier = $this->cashierWithOpenRegister();

        $register = $this->actingAs($cashier)->getJson($this->pos('state'))->json('data.register');
        $this->assertNull($register['expected_cash_amount']);
        $this->assertSame([], $register['totals_by_payment_method']);

        $closed = $this->actingAs($cashier)->postJson($this->pos('register.close'), ['counted_cash_amount' => 90])->assertOk()->json('data');
        $this->assertNull($closed['difference_amount']);
        $this->assertTrue($closed['blind']);

        $report = route('admin.pos.register.report', ['company' => $this->company->uuid, 'session' => $closed['uuid']]);
        $this->actingAs($cashier)->get($report)->assertOk()->assertSee('CONFERÊNCIA COM O GERENTE')->assertDontSee('FALTA DE');
        // A dona vê a falta de R$ 10,00.
        $this->actingAs($this->owner)->get($report)->assertOk()->assertSee('FALTA DE R$ 10,00');
    }

    #[Test]
    public function roles_are_created_and_edited_with_screens_and_register_actions(): void
    {
        $this->inPanel($this->owner);
        $data = StoreRoleResource::fillPermissions(['name' => 'Gerente', 'description' => 'Dia a dia'], [
            Permission::POS_USE, Permission::POS_CANCEL_SALE, Permission::screen(ProductResource::class), Permission::screen(OrderResource::class),
        ]);

        Livewire::test(CreateStoreRole::class)->fillForm($data)->call('create')->assertHasNoFormErrors();

        $role = StoreRole::where('company_id', $this->company->id)->where('name', 'Gerente')->sole();
        $this->assertEqualsCanonicalizing(
            [Permission::POS_USE, Permission::POS_CANCEL_SALE, Permission::screen(ProductResource::class), Permission::screen(OrderResource::class)],
            $role->permissionKeys(),
        );

        Livewire::test(EditStoreRole::class, ['record' => $role->uuid])
            ->assertFormSet(StoreRoleResource::fillPermissions([], $role->permissionKeys()))
            ->fillForm(StoreRoleResource::fillPermissions(['name' => 'Gerente'], [Permission::POS_USE]))
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame([Permission::POS_USE], $role->fresh()->permissionKeys());

        // Nome repetido na mesma loja, não.
        Livewire::test(CreateStoreRole::class)->fillForm(['name' => 'Gerente'])->call('create')->assertHasFormErrors(['name' => 'unique']);
    }

    #[Test]
    public function only_someone_allowed_changes_roles_and_employees(): void
    {
        $manager = $this->employee($this->role('Gerente', [
            Permission::screen(StoreRoleResource::class), Permission::screen(UserResource::class),
        ]), 'Gerente');
        $cashierRole = $this->role('Caixa', [Permission::POS_USE]);
        $this->inPanel($manager);

        $this->get(StoreRoleResource::getUrl())->assertOk();

        // O gerente cadastra um operador de caixa…
        Livewire::test(CreateUser::class)
            ->fillForm(['email' => 'joana@exemplo.com', 'name' => 'Joana', 'password' => 'senha12345', 'store_role_id' => $cashierRole->id])
            ->call('create')->assertHasNoFormErrors();
        $joana = User::where('email', 'joana@exemplo.com')->sole();
        $this->assertSame($cashierRole->id, $joana->storeRoleIn($this->company)->id);
        $this->assertFalse($joana->isOwnerOf($this->company));

        // …mas não cadastra dono (o botão nem aparece para ele), não mexe na dona nem no próprio acesso.
        Livewire::test(CreateUser::class)->assertFormFieldIsHidden('is_owner');

        $access = app(StoreAccess::class);
        $this->assertRefused(fn () => $access->grant($this->company, $manager, User::factory()->create(), true, null), 'Só um dono pode cadastrar');
        $this->assertRefused(fn () => $access->change($this->company, $manager, $this->owner, false, $cashierRole->id), 'Só um dono');
        $this->assertRefused(fn () => $access->change($this->company, $manager, $manager, true, null), 'próprio acesso');
        $this->assertRefused(fn () => $access->remove($this->company, $manager, $this->owner), 'Só um dono');

        // A dona não deixa a loja sem dono.
        $this->assertRefused(fn () => $access->change($this->company, $this->owner, $this->owner, false, $cashierRole->id), 'próprio acesso');
        $second = User::factory()->create();
        $access->grant($this->company, $this->owner, $second, true, null);
        $this->assertTrue($second->isOwnerOf($this->company));
        $access->change($this->company, $second, $this->owner, false, $cashierRole->id);
        $this->assertRefused(fn () => $access->remove($this->company, $this->owner, $second), 'Só um dono');

        // Perfil de outra loja não vale.
        // (Dentro do painel o Filament poria a loja aberta no perfil; aqui é gravado direto na outra loja.)
        $foreign = StoreRole::create(['company_id' => $this->company->id, 'name' => 'Intruso']);
        $foreign->forceFill(['company_id' => Company::factory()->create()->id])->saveQuietly();
        $this->assertRefused(fn () => $access->change($this->company, $second, $joana, false, $foreign->id), 'Escolha o perfil');
    }

    #[Test]
    public function the_last_owner_cannot_leave(): void
    {
        $other = User::factory()->create();
        $access = app(StoreAccess::class);
        $access->grant($this->company, $this->owner, $other, true, null);
        $access->remove($this->company, $this->owner, $other);

        $helper = User::factory()->create();
        $access->grant($this->company, $this->owner, $helper, true, null);
        $access->change($this->company, $helper, $this->owner, false, $this->role('Caixa', [Permission::POS_USE])->id);

        $this->assertRefused(fn () => $access->change($this->company, $this->owner, $helper, false, null), 'Só um dono');
        $this->assertRefused(fn () => $access->remove($this->company, $this->owner, $helper), 'Só um dono');
        $this->assertTrue($helper->isOwnerOf($this->company));
    }

    #[Test]
    public function everyone_sets_their_own_pos_pin(): void
    {
        $cashier = $this->employee($this->role('Caixa', [Permission::POS_USE]));
        $this->inPanel($cashier);

        Livewire::test(PosPin::class)->fillForm(['pin' => '12a4', 'pin_confirmation' => '12a4'])->call('save')->assertHasFormErrors(['pin']);
        Livewire::test(PosPin::class)->fillForm(['pin' => '1234', 'pin_confirmation' => '9999'])->call('save')->assertHasFormErrors(['pin_confirmation']);
        Livewire::test(PosPin::class)->fillForm(['pin' => '1234', 'pin_confirmation' => '1234'])->call('save')->assertHasNoFormErrors();

        $this->assertTrue(app(ManagerApproval::class)->hasPin($this->company, $cashier));
        $this->assertNotSame('1234', \DB::table('companies_users')->where('user_id', $cashier->id)->value('pos_pin'));
    }

    private function assertRefused(callable $fn, string $message): void
    {
        try {
            $fn();
            $this->fail("Deveria recusar: {$message}");
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, collect($e->errors())->flatten()->implode(' '));
        }
    }
}
