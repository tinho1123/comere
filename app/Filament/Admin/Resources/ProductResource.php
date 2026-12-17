<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\ProductResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\CompanyFiscalSetting;
use App\Models\Product;
use App\Models\ProductSubcategory;
use App\Rules\Barcode;
use App\Support\ProductPendency;
use BackedEnum;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Resources\Resource;
use Filament\Schemas;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ProductResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?string $navigationLabel = 'Produtos';

    protected static ?string $modelLabel = 'Produto';

    protected static ?string $pluralModelLabel = 'Produtos';

    public static function getNavigationGroup(): ?string
    {
        return 'Estoque';
    }

    public static function form(Schema $form): Schema
    {
        return $form
            ->columns(1)
            ->schema([
                Forms\Components\TextInput::make('name')
                    ->label('Nome')
                    ->required()
                    ->maxLength(255)
                    ->extraAttributes(['data-tour' => 'produto-nome']),
                Forms\Components\TextInput::make('barcode')
                    ->label('Código de barras (EAN)')
                    ->placeholder('Bipe o produto ou digite o código')
                    ->helperText('Opcional. Usado para vender bipando no PDV do módulo Varejo.')
                    ->maxLength(32)
                    ->prefixIcon('heroicon-o-qr-code')
                    ->rule(new Barcode)
                    ->unique(
                        ignoreRecord: true,
                        modifyRuleUsing: fn ($rule) => $rule->where('company_id', Filament::getTenant()?->id),
                    )
                    ->validationMessages(['unique' => 'Já existe um produto com este código de barras.'])
                    ->extraInputAttributes(['autocomplete' => 'off', 'inputmode' => 'numeric']),
                Schemas\Components\Grid::make(2)
                    ->schema([
                        Forms\Components\Select::make('unit_type')
                            ->label('Vendido por')
                            ->options(Product::unitOptions())
                            ->default(Product::UNIT)
                            ->selectablePlaceholder(false)
                            ->live()
                            ->helperText('Quilo: o preço é do kg e a quantidade aceita 3 casas (ex.: 0,532).'),
                        Forms\Components\TextInput::make('scale_code')
                            ->label('Código na balança (PLU)')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(999999)
                            ->placeholder('Ex.: 12')
                            ->helperText('O mesmo código cadastrado na balança. A etiqueta impressa por ela é lida no PDV.')
                            ->unique(
                                ignoreRecord: true,
                                modifyRuleUsing: fn ($rule) => $rule->where('company_id', Filament::getTenant()?->id),
                            )
                            ->validationMessages(['unique' => 'Outro produto já usa este código de balança.'])
                            ->visible(fn () => (bool) Filament::getTenant()?->retailSettings()->bool('scale_enabled')),
                        Forms\Components\Toggle::make('tracks_expiry')
                            ->label('Controla validade (lotes)')
                            ->helperText('Para perecíveis: cada entrada vira um lote com validade e a venda baixa do que vence primeiro.')
                            ->visible(fn () => (bool) Filament::getTenant()?->isRetail())
                            ->columnSpanFull(),
                    ]),
                Forms\Components\Textarea::make('description')
                    ->label('Descrição')
                    ->required()
                    ->maxLength(65535)
                    ->columnSpanFull(),
                Schemas\Components\Grid::make(3)
                    ->schema([
                        Forms\Components\TextInput::make('amount')
                            ->label('Preço')
                            ->numeric()
                            ->prefix('R$')
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, Set $set, Get $get) {
                                $set('total_amount', (float) $state - (float) $get('discounts'));
                                static::updateMarginPreview($set, $get);
                            }),
                        Forms\Components\TextInput::make('discounts')
                            ->label('Descontos')
                            ->numeric()
                            ->default(0)
                            ->prefix('R$')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, Set $set, Get $get) {
                                $set('total_amount', (float) $get('amount') - (float) $state);
                                static::updateMarginPreview($set, $get);
                            }),
                        Forms\Components\TextInput::make('total_amount')
                            ->label('Preço Final')
                            ->numeric()
                            ->prefix('R$')
                            ->required()
                            ->disabled()
                            ->dehydrated(),
                    ]),
                Schemas\Components\Section::make('Custo e Margem')
                    ->description('Usado só para calcular o lucro no dashboard. Não aparece para o cliente em nenhuma tela do marketplace.')
                    ->schema([
                        Schemas\Components\Grid::make(3)
                            ->schema([
                                Forms\Components\TextInput::make('cost')
                                    ->label('Custo de aquisição')
                                    ->numeric()
                                    ->prefix('R$')
                                    ->minValue(0)
                                    ->nullable()
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Set $set, Get $get) => static::updateMarginPreview($set, $get))
                                    ->helperText('Opcional. Deixe em branco ou 0,00 se não quiser acompanhar o custo deste produto.'),
                                Forms\Components\TextInput::make('margin_percent_preview')
                                    ->label('Margem bruta')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->afterStateHydrated(fn (Set $set, Get $get) => static::updateMarginPreview($set, $get))
                                    ->helperText('Calculada: (Preço Final − Custo) ÷ Preço Final'),
                                Forms\Components\TextInput::make('margin_profit_preview')
                                    ->label('Lucro por unidade')
                                    ->prefix('R$')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->belowContent(fn (Get $get) => new HtmlString(static::marginStatusBadge($get))),
                            ]),
                        Schemas\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\TextInput::make('stock_cost_preview')
                                    ->label('Custo total em estoque')
                                    ->prefix('R$')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->afterStateHydrated(fn (Set $set, Get $get) => static::updateMarginPreview($set, $get))
                                    ->helperText('Custo de aquisição × quantidade em estoque.'),
                                Forms\Components\TextInput::make('stock_profit_preview')
                                    ->label('Lucro pretendido')
                                    ->prefix('R$')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->helperText('Lucro por unidade × quantidade em estoque, se vender tudo.'),
                            ]),
                    ]),
                Schemas\Components\Grid::make(3)
                    ->schema([
                        Forms\Components\TextInput::make('quantity')
                            ->label(fn (Get $get) => $get('unit_type') === Product::KG ? 'Estoque (kg)' : 'Quantidade')
                            ->numeric()
                            ->step(fn (Get $get) => $get('unit_type') === Product::KG ? 0.001 : 1)
                            ->required()
                            ->default(1)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Set $set, Get $get) => static::updateMarginPreview($set, $get)),
                        Forms\Components\Select::make('category_id')
                            ->label('Categoria')
                            ->relationship('category', 'name')
                            ->searchable()
                            ->preload()
                            ->required(),
                        Forms\Components\Select::make('subcategory_id')
                            ->label('Subcategoria')
                            ->relationship('subcategory', 'name', fn ($query) => $query->where('company_id', Filament::getTenant()->id)->where('active', true))
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->placeholder('Nenhuma'),
                    ]),
                Schemas\Components\Section::make('Fiscal (NFC-e)')
                    ->description('Necessário para emitir a nota do consumidor. O NCM vem na nota do fornecedor ou com o contador. CFOP e CSOSN/CST em branco usam o padrão da loja.')
                    ->collapsible()
                    ->collapsed(fn (?Product $record) => filled($record?->ncm))
                    ->schema([
                        Schemas\Components\Grid::make(3)->schema([
                            Forms\Components\TextInput::make('ncm')
                                ->label('NCM')
                                ->mask('99999999')
                                ->rule('regex:/^\d{8}$/')
                                ->validationMessages(['regex' => 'O NCM tem 8 números.'])
                                ->required(fn () => (bool) CompanyFiscalSetting::where('company_id', Filament::getTenant()?->id)->value('nfce_enabled'))
                                ->helperText('8 números. Ex.: arroz 10063021.'),
                            Forms\Components\TextInput::make('cest')
                                ->label('CEST')
                                ->mask('9999999')
                                ->helperText('Só para produtos com substituição tributária.'),
                            Forms\Components\Select::make('origin')
                                ->label('Origem')
                                ->options([0 => '0 — Nacional', 1 => '1 — Importado direto', 2 => '2 — Importado (mercado interno)'])
                                ->default(0)
                                ->selectablePlaceholder(false),
                            Forms\Components\TextInput::make('cfop')
                                ->label('CFOP')
                                ->mask('9999')
                                ->placeholder('Padrão da loja'),
                            Forms\Components\TextInput::make('tax_code')
                                ->label('CSOSN / CST')
                                ->maxLength(3)
                                ->placeholder('Padrão da loja')
                                ->helperText('Simples: CSOSN (3 dígitos). Regime normal: CST (2).'),
                            Forms\Components\TextInput::make('icms_rate')
                                ->label('Alíquota ICMS (%)')
                                ->numeric()->minValue(0)->maxValue(100)
                                ->placeholder('Padrão da loja')
                                ->helperText('Só regime normal.'),
                        ]),
                    ]),

                Schemas\Components\Section::make('Reposição')
                    ->description('Usado na sugestão de reposição por fornecedor.')
                    ->schema([
                        Schemas\Components\Grid::make(3)
                            ->schema([
                                Forms\Components\Select::make('supplier_id')
                                    ->label('Fornecedor')
                                    ->relationship('supplier', 'name', fn ($query) => $query->where('company_id', Filament::getTenant()->id))
                                    ->searchable()
                                    ->preload()
                                    ->nullable()
                                    ->placeholder('Nenhum'),
                                Forms\Components\TextInput::make('purchase_unit_size')
                                    ->label('Unidade de compra')
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(1)
                                    ->helperText('Ex: 12 se o fornecedor só vende em fardo de 12.'),
                                Forms\Components\TextInput::make('min_stock')
                                    ->label('Estoque mínimo')
                                    ->numeric()
                                    ->minValue(0)
                                    ->nullable()
                                    ->helperText('Opcional. Margem de segurança além da venda projetada.'),
                            ]),
                    ]),
                Schemas\Components\Section::make('Configurações de Fiado')
                    ->schema([
                        Forms\Components\Toggle::make('is_for_favored')
                            ->label('Disponível para Fiado')
                            ->live(),
                        Forms\Components\TextInput::make('favored_price')
                            ->label('Preço no Fiado')
                            ->numeric()
                            ->prefix('R$')
                            ->visible(fn (Get $get): bool => $get('is_for_favored')),
                    ]),
                Schemas\Components\Section::make('Disponibilidade')
                    ->schema([
                        Forms\Components\Toggle::make('is_marketplace')
                            ->label('Disponível no Marketplace')
                            ->helperText('Ative para que este produto apareça no catálogo de delivery/marketplace.')
                            ->default(false),
                    ]),
                Schemas\Components\Section::make('Acréscimos por forma de pagamento')
                    ->description('Defina acréscimos aplicados ao valor do item conforme a forma de pagamento escolhida.')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Schemas\Components\Grid::make(3)->schema([
                            Forms\Components\Placeholder::make('_label_cash')->hiddenLabel()->content('Dinheiro'),
                            Forms\Components\Select::make('payment_surcharges.cash.type')
                                ->label('Tipo')->options(['percent' => 'Porcentagem (%)', 'fixed' => 'Valor fixo (R$)'])->default('percent')->native(false),
                            Forms\Components\TextInput::make('payment_surcharges.cash.amount')
                                ->label('Acréscimo')->numeric()->default(0)->minValue(0)->step(0.01),
                        ]),
                        Schemas\Components\Grid::make(3)->schema([
                            Forms\Components\Placeholder::make('_label_debit')->hiddenLabel()->content('Cartão de Débito'),
                            Forms\Components\Select::make('payment_surcharges.debit.type')
                                ->label('Tipo')->options(['percent' => 'Porcentagem (%)', 'fixed' => 'Valor fixo (R$)'])->default('percent')->native(false),
                            Forms\Components\TextInput::make('payment_surcharges.debit.amount')
                                ->label('Acréscimo')->numeric()->default(0)->minValue(0)->step(0.01),
                        ]),
                        Schemas\Components\Grid::make(3)->schema([
                            Forms\Components\Placeholder::make('_label_credit')->hiddenLabel()->content('Cartão de Crédito'),
                            Forms\Components\Select::make('payment_surcharges.credit.type')
                                ->label('Tipo')->options(['percent' => 'Porcentagem (%)', 'fixed' => 'Valor fixo (R$)'])->default('percent')->native(false),
                            Forms\Components\TextInput::make('payment_surcharges.credit.amount')
                                ->label('Acréscimo')->numeric()->default(0)->minValue(0)->step(0.01),
                        ]),
                        Schemas\Components\Grid::make(3)->schema([
                            Forms\Components\Placeholder::make('_label_pix')->hiddenLabel()->content('Pix'),
                            Forms\Components\Select::make('payment_surcharges.pix.type')
                                ->label('Tipo')->options(['percent' => 'Porcentagem (%)', 'fixed' => 'Valor fixo (R$)'])->default('percent')->native(false),
                            Forms\Components\TextInput::make('payment_surcharges.pix.amount')
                                ->label('Acréscimo')->numeric()->default(0)->minValue(0)->step(0.01),
                        ]),
                    ]),
                Forms\Components\FileUpload::make('image')
                    ->image()
                    ->disk('public')
                    ->directory(fn () => 'store/'.Filament::getTenant()->uuid.'/products')
                    ->maxSize(1024)
                    ->imageResizeMode('contain')
                    ->imageResizeTargetWidth(800)
                    ->imageResizeTargetHeight(800)
                    ->imageResizeUpscale(false)
                    ->getUploadedFileNameForStorageUsing(
                        fn (TemporaryUploadedFile $file) => (string) Str::uuid().'.'.$file->getClientOriginalExtension()
                    ),
                Forms\Components\Toggle::make('active')
                    ->label('Ativo')
                    ->required()
                    ->default(true),
                Forms\Components\Toggle::make('isCool')
                    ->label('Gelado?')
                    ->default(false),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('image')
                    ->label('Imagem')
                    ->disk('public')
                    ->size(50)
                    ->circular(false)
                    ->defaultImageUrl(fn (): string => 'data:image/svg+xml;base64,'.base64_encode(
                        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="#9ca3af" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="M21 15l-5-5L5 21"/></svg>'
                    )),
                Tables\Columns\TextColumn::make('name')
                    ->label('Nome')
                    ->searchable(),
                Tables\Columns\TextColumn::make('barcode')
                    ->label('Código de barras')
                    ->placeholder('—')
                    ->searchable()
                    ->copyable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Preço')
                    ->money('BRL')
                    ->sortable(),
                Tables\Columns\TextColumn::make('cost')
                    ->label('Custo')
                    ->money('BRL')
                    ->placeholder('Sem custo')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Quantidade')
                    ->formatStateUsing(fn ($state, Product $record) => $record->formatQuantity())
                    ->sortable(),
                Tables\Columns\TextColumn::make('supplier.name')
                    ->label('Fornecedor')
                    ->placeholder('Nenhum')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('category.name')
                    ->label('Categoria')
                    ->sortable()
                    ->color('primary')
                    ->icon('heroicon-o-pencil-square')
                    ->iconPosition('after')
                    ->action(
                        Actions\Action::make('edit_category')
                            ->label('Alterar categoria')
                            ->modalHeading('Alterar Categoria / Subcategoria')
                            ->fillForm(fn (Product $record): array => [
                                'category_id' => $record->category_id,
                                'subcategory_id' => $record->subcategory_id,
                            ])
                            ->form(fn (): array => [
                                Forms\Components\Select::make('category_id')
                                    ->label('Categoria')
                                    ->relationship('category', 'name')
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(fn (Set $set) => $set('subcategory_id', null)),
                                Forms\Components\Select::make('subcategory_id')
                                    ->label('Subcategoria')
                                    ->options(fn (Get $get): array => ProductSubcategory::where('company_id', Filament::getTenant()->id)
                                        ->where('active', true)
                                        ->pluck('name', 'id')
                                        ->toArray()
                                    )
                                    ->nullable()
                                    ->placeholder('Nenhuma'),
                            ])
                            ->action(fn (Product $record, array $data) => $record->update([
                                'category_id' => $data['category_id'],
                                'subcategory_id' => $data['subcategory_id'],
                            ]))
                    ),
                Tables\Columns\TextColumn::make('subcategory.name')
                    ->label('Subcategoria')
                    ->placeholder('—')
                    ->sortable()
                    ->color('primary')
                    ->icon('heroicon-o-pencil-square')
                    ->iconPosition('after')
                    ->action(
                        Actions\Action::make('edit_subcategory')
                            ->label('Alterar subcategoria')
                            ->modalHeading('Alterar Subcategoria')
                            ->fillForm(fn (Product $record): array => [
                                'subcategory_id' => $record->subcategory_id,
                            ])
                            ->form(fn (): array => [
                                Forms\Components\Select::make('subcategory_id')
                                    ->label('Subcategoria')
                                    ->options(fn (): array => ProductSubcategory::where('company_id', Filament::getTenant()->id)
                                        ->where('active', true)
                                        ->pluck('name', 'id')
                                        ->toArray()
                                    )
                                    ->nullable()
                                    ->placeholder('Nenhuma'),
                            ])
                            ->action(fn (Product $record, array $data) => $record->update([
                                'subcategory_id' => $data['subcategory_id'],
                            ]))
                    ),
                Tables\Columns\TextColumn::make('active')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Ativo' : 'Inativo')
                    ->color(fn (bool $state): string => $state ? 'success' : 'danger'),
                Tables\Columns\TextColumn::make('is_marketplace')
                    ->label('Marketplace')
                    ->badge()
                    ->icon(fn (bool $state): string => $state ? 'heroicon-o-globe-alt' : 'heroicon-o-minus-circle')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Visível' : 'Oculto')
                    ->color(fn (bool $state): string => $state ? 'info' : 'gray'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Criado em')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('pendencia')
                    ->label('Pendência de cadastro')
                    ->options(ProductPendency::options())
                    ->query(fn (Builder $query, array $data) => ProductPendency::apply($query, $data['value'] ?? null)),
            ])
            ->actions([
                Actions\EditAction::make()
                    ->extraAttributes(['data-tour' => 'produto-editar']),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('Nenhum produto cadastrado')
            ->emptyStateDescription('Cadastre um produto para começar a vender.')
            ->emptyStateIcon('heroicon-o-shopping-bag');
    }

    public static function getRelations(): array
    {
        return [
            ProductResource\RelationManagers\BatchesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }

    protected static function updateMarginPreview(Set $set, Get $get): void
    {
        $price = (float) ($get('total_amount') ?? 0);
        $cost = $get('cost');
        $cost = ($cost === null || $cost === '') ? null : (float) $cost;

        if ($cost === null || $cost <= 0 || $price <= 0) {
            $set('margin_percent_preview', null);
            $set('margin_profit_preview', null);
            $set('stock_cost_preview', null);
            $set('stock_profit_preview', null);

            return;
        }

        $profit = $price - $cost;
        $percent = ($profit / $price) * 100;
        $quantity = (int) ($get('quantity') ?? 0);

        $set('margin_percent_preview', number_format($percent, 1, ',', '.').'%');
        $set('margin_profit_preview', number_format($profit, 2, ',', '.'));
        $set('stock_cost_preview', number_format($cost * $quantity, 2, ',', '.'));
        $set('stock_profit_preview', number_format($profit * $quantity, 2, ',', '.'));
    }

    protected static function marginStatusBadge(Get $get): string
    {
        $price = (float) ($get('total_amount') ?? 0);
        $cost = $get('cost');
        $cost = ($cost === null || $cost === '') ? null : (float) $cost;

        if ($cost === null || $cost <= 0 || $price <= 0) {
            $label = 'Sem custo informado';
            $color = 'gray';
        } else {
            $percent = (($price - $cost) / $price) * 100;

            [$label, $color] = match (true) {
                $percent >= 45 => ['Margem saudável', 'success'],
                $percent >= 20 => ['Margem apertada', 'warning'],
                default => ['Margem baixa', 'danger'],
            };
        }

        return Blade::render('<x-filament::badge color="'.$color.'">'.$label.'</x-filament::badge>');
    }
}
