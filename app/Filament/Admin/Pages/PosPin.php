<?php

namespace App\Filament\Admin\Pages;

use App\Services\Retail\ManagerApproval;
use App\Support\Permission;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Cada pessoa cria a própria senha numérica do caixa. Com ela, autoriza no
 * caixa de outra pessoa o que o perfil dela permite (cancelar, sangria,
 * desconto). Vale para todos da loja, por isso não é uma tela do RBAC.
 */
class PosPin extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-key';

    protected static ?string $title = 'Minha senha do caixa';

    protected static ?string $slug = 'minha-senha-do-caixa';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.admin.pages.pos-pin';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill();
    }

    public function form(Schema $schema): Schema
    {
        $company = Filament::getTenant();
        $user = auth()->user();
        $approval = app(ManagerApproval::class);
        $can = array_filter(ManagerApproval::authorizable(), fn ($p) => $user->canIn($company, $p));

        return $schema->schema([
            Section::make($approval->hasPin($company, $user) ? 'Trocar a senha do caixa' : 'Criar a senha do caixa')
                ->description($can
                    ? 'Com ela você autoriza no caixa: '.implode('; ', array_map(fn ($p) => mb_strtolower(Permission::label($p)), $can)).'.'
                    : 'Seu perfil não autoriza nada no caixa hoje. A senha passa a valer se o perfil ganhar essas permissões.')
                ->schema([
                    TextInput::make('pin')->label('Senha (4 a 8 números)')->password()->revealable()
                        ->required()->regex('/^\d{4,8}$/')->validationMessages(['regex' => 'Use de 4 a 8 números.']),
                    TextInput::make('pin_confirmation')->label('Repita a senha')->password()
                        ->required()->same('pin')->validationMessages(['same' => 'As senhas não batem.']),
                ])
                ->columns(2),
        ])->statePath('data');
    }

    public function save(): void
    {
        $data = $this->form->getState();

        try {
            app(ManagerApproval::class)->setPin(Filament::getTenant(), auth()->user(), $data['pin']);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['data.pin' => $e->errors()['pin'] ?? 'Senha inválida.']);
        }

        $this->form->fill();
        Notification::make()->title('Senha do caixa salva')->success()->send();
    }
}
