<?php

namespace Tests\Feature\Auth;

use App\Filament\Admin\Pages\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RememberMeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_login_with_remember_me_stores_the_remember_token(): void
    {
        $user = User::factory()->create(['email' => 'dono@loja.com', 'password' => bcrypt('segredo123')]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(Login::class)
            ->fillForm(['email' => 'dono@loja.com', 'password' => 'segredo123', 'remember' => true])
            ->call('authenticate')
            ->assertHasNoFormErrors();

        $this->assertAuthenticatedAs($user);
        $this->assertNotEmpty($user->fresh()->remember_token);
    }

    #[Test]
    public function admin_login_without_remember_me_does_not_store_a_token(): void
    {
        $user = User::factory()->create(['email' => 'dono@loja.com', 'password' => bcrypt('segredo123'), 'remember_token' => null]);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(Login::class)
            ->fillForm(['email' => 'dono@loja.com', 'password' => 'segredo123', 'remember' => false])
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->fresh()->remember_token);
    }

    #[Test]
    public function legacy_login_no_longer_requires_the_remember_checkbox(): void
    {
        User::factory()->create(['email' => 'dono@loja.com', 'password' => bcrypt('segredo123')]);

        $this->post('/login', ['email' => 'dono@loja.com', 'password' => 'segredo123'])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticated();
    }

    #[Test]
    public function legacy_login_with_remember_sets_the_recaller_cookie(): void
    {
        User::factory()->create(['email' => 'dono@loja.com', 'password' => bcrypt('segredo123')]);

        $response = $this->post('/login', ['email' => 'dono@loja.com', 'password' => 'segredo123', 'remember' => 'on']);

        $response->assertCookie(Auth::guard('web')->getRecallerName());
    }
}
