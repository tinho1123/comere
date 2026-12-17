<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\UserResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\StoreRole;
use App\Models\User;
use App\Services\Retail\ManagerApproval;
use App\Services\StoreAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class UserResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = User::class;

    // O Filament vincularia sozinho todo usuário criado aqui à loja aberta, e
    // vínculo sem perfil é de dono. Quem vincula, com o perfil escolhido, é o
    // StoreAccess (CreateUser); a lista filtra a loja em getEloquentQuery().
    protected static bool $isScopedToTenant = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Funcionários';

    protected static ?string $modelLabel = 'funcionário';

    protected static ?string $pluralModelLabel = 'Funcionários';

    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): ?string
    {
        return 'Gestão';
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Dados de acesso')
                ->schema([
                    TextInput::make('email')
                        ->label('E-mail')
                        ->email()
                        ->required()
                        ->maxLength(255)
                        ->extraAttributes(['data-tour' => 'usuario-email'])
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (string $context, ?string $state, Set $set) {
                            if ($context !== 'create' || blank($state)) {
                                return;
                            }

                            // Não expõe o nome do usuário encontrado (evita vazar dado de conta alheia
                            // só por saber/adivinhar o e-mail) — apenas sinaliza que a conta já existe.
                            $set('_email_exists', User::where('email', $state)->exists());
                        })
                        ->disabled(fn (string $context) => $context === 'edit'),

                    TextInput::make('name')
                        ->label('Nome')
                        ->required()
                        ->maxLength(255)
                        ->disabled(fn (Get $get, string $context) => $context === 'create' && (bool) $get('_email_exists'))
                        ->dehydrated(fn (Get $get, string $context) => ! ($context === 'create' && (bool) $get('_email_exists'))),

                    Hidden::make('_email_exists')
                        ->default(false),

                    Placeholder::make('_notice_email_exists')
                        ->label('')
                        ->content('Este e-mail já possui uma conta. Informe a senha dessa conta para vinculá-la a esta loja.')
                        ->columnSpanFull()
                        ->visible(fn (Get $get, string $context) => $context === 'create' && (bool) $get('_email_exists')),

                    TextInput::make('password')
                        ->label(fn (Get $get) => (bool) $get('_email_exists') ? 'Senha da conta existente' : 'Senha')
                        ->password()
                        ->revealable()
                        ->minLength(fn (Get $get) => (bool) $get('_email_exists') ? null : 8)
                        ->dehydrated(fn (?string $state) => filled($state))
                        ->dehydrateStateUsing(fn (?string $state, Get $get) => (bool) $get('_email_exists') ? $state : Hash::make($state))
                        ->visible(fn (string $context) => $context !== 'edit')
                        ->required(fn (string $context) => $context === 'create'),
                ])
                ->columns(2),

            Section::make('Acesso nesta loja')
                ->description('O dono acessa tudo. Os outros acessam o que o perfil permite (Configurações › Perfis de acesso).')
                ->schema(static::accessFields())
                ->columns(2),
        ]);
    }

    /** Dono ou perfil — usado no cadastro e na ação "Acesso" da lista. */
    public static function accessFields(): array
    {
        return [
            Toggle::make('is_owner')
                ->label('Dono da loja (acesso a tudo)')
                ->live()
                ->visible(fn () => auth()->user()->isOwnerOf(Filament::getTenant()))
                ->columnSpanFull(),
            Select::make('store_role_id')
                ->label('Perfil de acesso')
                ->options(fn () => StoreRole::where('company_id', Filament::getTenant()->id)->orderBy('name')->pluck('name', 'id'))
                ->required(fn (Get $get) => ! $get('is_owner'))
                ->hidden(fn (Get $get) => (bool) $get('is_owner'))
                ->helperText(fn () => StoreRole::where('company_id', Filament::getTenant()->id)->exists()
                    ? null
                    : 'Nenhum perfil criado ainda: crie em Configurações › Perfis de acesso.'),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Nome')
                    ->icon('heroicon-o-user-circle')
                    ->weight('medium')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('email')
                    ->label('E-mail')
                    ->icon('heroicon-o-envelope')
                    ->color('gray')
                    ->copyable()
                    ->searchable()
                    ->sortable(),

                TextColumn::make('access')
                    ->label('Acesso')
                    ->badge()
                    ->state(fn (User $record) => $record->isOwnerOf(Filament::getTenant())
                        ? 'Dono'
                        : ($record->storeRoleIn(Filament::getTenant())?->name ?? 'Sem perfil'))
                    ->color(fn (string $state) => match ($state) {
                        'Dono' => 'success',
                        'Sem perfil' => 'danger',
                        default => 'primary',
                    }),

                IconColumn::make('pos_pin')
                    ->label('Senha do caixa')
                    ->boolean()
                    ->state(fn (User $record) => app(ManagerApproval::class)->hasPin(Filament::getTenant(), $record))
                    ->tooltip('Cada pessoa cria a sua no menu do usuário › Minha senha do caixa'),

                TextColumn::make('created_at')
                    ->label('Na equipe desde')
                    ->date('d/m/Y')
                    ->sortable(),
            ])
            ->actions([
                Action::make('access')
                    ->label('Acesso')
                    ->icon('heroicon-o-shield-check')
                    ->visible(fn (User $record) => ! $record->is(auth()->user()))
                    ->fillForm(fn (User $record) => [
                        'is_owner' => $record->isOwnerOf(Filament::getTenant()),
                        'store_role_id' => $record->storeRoleIn(Filament::getTenant())?->id,
                    ])
                    ->schema(fn () => static::accessFields())
                    ->action(fn (User $record, array $data) => static::attempt('Acesso atualizado', fn () => app(StoreAccess::class)->change(
                        Filament::getTenant(), auth()->user(), $record,
                        (bool) ($data['is_owner'] ?? false), isset($data['store_role_id']) ? (int) $data['store_role_id'] : null,
                    ))),
                Action::make('remove')
                    ->label('Remover da loja')
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('A pessoa perde o acesso a esta loja. A conta dela continua existindo.')
                    ->visible(fn (User $record) => ! $record->is(auth()->user()))
                    ->action(fn (User $record) => static::attempt('Removido da loja', fn () => app(StoreAccess::class)->remove(Filament::getTenant(), auth()->user(), $record))),
            ])
            ->emptyStateHeading('Nenhum funcionário nesta loja')
            ->emptyStateDescription('Cadastre quem trabalha na loja e escolha o perfil de acesso de cada um.')
            ->emptyStateIcon('heroicon-o-users');
    }

    /** Regra de acesso recusada vira aviso na tela, não erro escondido no formulário. */
    private static function attempt(string $success, callable $change): void
    {
        try {
            $change();
            Notification::make()->title($success)->success()->send();
        } catch (ValidationException $e) {
            Notification::make()->title('Não foi possível')->body(collect($e->errors())->flatten()->first())->danger()->send();
        }
    }

    public static function getEloquentQuery(): Builder
    {
        $company = filament()->getTenant();

        return parent::getEloquentQuery()
            ->whereHas('companies', fn (Builder $q) => $q->where('companies.id', $company->id));
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
        ];
    }
}
