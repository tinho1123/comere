<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\StoreRoleResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\StoreRole;
use App\Support\Permission;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * Perfis de acesso da loja (RBAC): cada perfil marca as telas do painel e as
 * ações do caixa que os funcionários com ele podem usar. Nenhum vem pronto.
 */
class StoreRoleResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = StoreRole::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shield-check';

    protected static ?string $navigationLabel = 'Perfis de acesso';

    protected static ?string $modelLabel = 'perfil de acesso';

    protected static ?string $pluralModelLabel = 'Perfis de acesso';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 21;

    protected static ?string $slug = 'perfis-de-acesso';

    protected static bool $hasTitleCaseModelLabel = false;

    /** Nome do campo do formulário de cada grupo de permissões. */
    public static function groupField(int $index): string
    {
        return 'permissions_'.$index;
    }

    public static function form(Schema $form): Schema
    {
        $sections = [];

        foreach (array_values(Permission::groups()) as $index => $permissions) {
            $group = array_keys(Permission::groups())[$index];

            $sections[] = Section::make($group)
                ->description($group === 'Caixa'
                    ? 'Sem uma ação marcada, o funcionário pede a senha de quem tem a permissão, no próprio caixa.'
                    : null)
                ->collapsible()
                ->schema([
                    CheckboxList::make(static::groupField($index))
                        ->hiddenLabel()
                        ->options($permissions)
                        ->bulkToggleable()
                        ->columns(2),
                ]);
        }

        return $form->schema([
            Section::make('Perfil')
                ->schema([
                    TextInput::make('name')
                        ->label('Nome')
                        ->placeholder('Ex.: Caixa, Gerente, Repositor')
                        ->required()
                        ->maxLength(60)
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule) => $rule->where('company_id', filament()->getTenant()->id)),
                    TextInput::make('description')
                        ->label('Descrição')
                        ->maxLength(255),
                ])
                ->columns(2),
            ...$sections,
        ]);
    }

    /** Junta as caixas de marcar de todos os grupos numa lista só. */
    public static function collectPermissions(array $data): array
    {
        $permissions = [];

        foreach (array_keys(array_values(Permission::groups())) as $index) {
            $permissions = array_merge($permissions, (array) ($data[static::groupField($index)] ?? []));
            unset($data[static::groupField($index)]);
        }

        return [$data, $permissions];
    }

    /** Espalha as permissões do perfil pelas caixas de cada grupo. */
    public static function fillPermissions(array $data, array $permissions): array
    {
        foreach (array_values(Permission::groups()) as $index => $groupPermissions) {
            $data[static::groupField($index)] = array_values(array_intersect($permissions, array_keys($groupPermissions)));
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Perfil')->weight('medium')->searchable()->sortable()
                    ->description(fn (StoreRole $record) => $record->description),
                TextColumn::make('permission_rows_count')->label('Permissões')->counts('permissionRows')
                    ->formatStateUsing(fn ($state) => $state.' de '.count(Permission::all())),
                TextColumn::make('users_count')->label('Funcionários')->counts('users'),
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make()
                    ->before(function (StoreRole $record, DeleteAction $action) {
                        if ($record->users()->exists()) {
                            Notification::make()->title('Perfil em uso')
                                ->body('Troque o perfil dos funcionários que o usam antes de apagar.')
                                ->danger()->send();
                            $action->cancel();
                        }
                    }),
            ])
            ->emptyStateHeading('Nenhum perfil ainda')
            ->emptyStateDescription('Crie perfis (ex.: Caixa, Gerente) e marque o que cada um acessa. O dono da loja acessa tudo sem perfil.')
            ->emptyStateIcon('heroicon-o-shield-check');
    }

    /** Só os perfis da loja aberta — explícito, sem depender do escopo global do painel. */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()?->id);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStoreRoles::route('/'),
            'create' => Pages\CreateStoreRole::route('/create'),
            'edit' => Pages\EditStoreRole::route('/{record}/edit'),
        ];
    }
}
