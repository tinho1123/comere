<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\ProductSubcategoryResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\ProductSubcategory;
use BackedEnum;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;

class ProductSubcategoryResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = ProductSubcategory::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationLabel = 'Subcategorias';

    protected static ?string $modelLabel = 'Subcategoria';

    protected static ?string $pluralModelLabel = 'Subcategorias';

    public static function getNavigationGroup(): ?string
    {
        return 'Gestão';
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Subcategoria')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nome')
                        ->required()
                        ->maxLength(100)
                        ->placeholder('Ex: 300ml, 500ml, Garrafa, Lata...'),

                    Forms\Components\Toggle::make('active')
                        ->label('Ativa')
                        ->default(true),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->where('company_id', Filament::getTenant()->id))
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nome')
                    ->icon('heroicon-o-tag')
                    ->weight('medium')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('products_count')
                    ->label('Produtos')
                    ->counts('products')
                    ->badge()
                    ->color('info'),

                Tables\Columns\TextColumn::make('active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Ativa' : 'Inativa')
                    ->color(fn (bool $state): string => $state ? 'success' : 'danger'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Criada em')
                    ->date('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                Actions\EditAction::make(),
                Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Nenhuma subcategoria cadastrada')
            ->emptyStateDescription('Cadastre subcategorias para organizar melhor seus produtos.')
            ->emptyStateIcon('heroicon-o-tag');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProductSubcategories::route('/'),
            'create' => Pages\CreateProductSubcategory::route('/create'),
            'edit' => Pages\EditProductSubcategory::route('/{record}/edit'),
        ];
    }
}
