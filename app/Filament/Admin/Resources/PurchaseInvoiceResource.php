<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\PurchaseInvoiceResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\Product;
use App\Models\ProductsCategories;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseInvoiceItem;
use BackedEnum;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

/**
 * Entrada de mercadoria pelo XML da NF-e do fornecedor (#96).
 */
class PurchaseInvoiceResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = PurchaseInvoice::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-arrow-down';

    protected static ?string $navigationLabel = 'Entrada de notas';

    protected static ?string $modelLabel = 'Nota de entrada';

    protected static ?string $pluralModelLabel = 'Notas de entrada';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Estoque';
    }

    public static function canCreate(): bool
    {
        return false; // entra pelo botão "Importar XML"
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id);
    }

    public static function money(mixed $value): string
    {
        return 'R$ '.number_format((float) $value, 2, ',', '.');
    }

    public static function form(Schema $form): Schema
    {
        return $form->columns(1)->schema([
            Section::make(fn (?PurchaseInvoice $record) => $record ? "NF-e {$record->number}".($record->series ? " · série {$record->series}" : '') : 'Nota')
                ->description(fn (?PurchaseInvoice $record) => $record?->isConfirmed()
                    ? 'Entrada feita em '.$record->confirmed_at->format('d/m/Y H:i').'. Esta nota não pode mais ser alterada.'
                    : 'Confira os itens: vínculo com o produto, quantas unidades vêm em cada embalagem e o preço de venda dos produtos novos. Depois clique em "Dar entrada no estoque".')
                ->schema([
                    Grid::make(4)->schema([
                        Placeholder::make('supplier_info')->label('Fornecedor')
                            ->content(fn (PurchaseInvoice $record) => new HtmlString(e($record->issuer_name).'<br><span style="opacity:.6">'.e(PurchaseInvoice::formatDocument($record->issuer_document)).'</span>')),
                        Placeholder::make('issued_info')->label('Emissão')
                            ->content(fn (PurchaseInvoice $record) => $record->issued_at?->format('d/m/Y H:i') ?? '—'),
                        Placeholder::make('total_info')->label('Total da nota')
                            ->content(fn (PurchaseInvoice $record) => self::money($record->total_amount)),
                        Placeholder::make('key_info')->label('Chave de acesso')
                            ->content(fn (PurchaseInvoice $record) => new HtmlString('<span style="font-family:monospace;font-size:12px;word-break:break-all">'.e(trim(chunk_split($record->access_key, 4, ' '))).'</span>')),
                    ]),
                    Grid::make(2)->schema([
                        Select::make('cost_method')
                            ->label('Custo dos produtos')
                            ->options([
                                PurchaseInvoice::COST_LAST => 'Último custo — o custo passa a ser o desta nota',
                                PurchaseInvoice::COST_AVERAGE => 'Custo médio — mistura com o estoque que já existe',
                            ])
                            ->selectablePlaceholder(false)
                            ->required(),
                        Select::make('new_products_category_id')
                            ->label('Categoria dos produtos novos')
                            ->options(fn () => ProductsCategories::orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->dehydrated(false)
                            ->helperText('Dá para mudar a categoria de cada produto depois.'),
                    ]),
                ]),

            Repeater::make('items')
                ->label('Itens da nota')
                ->relationship('items')
                ->addable(false)
                ->deletable(false)
                ->reorderable(false)
                ->collapsible()
                ->itemLabel(fn (array $state) => 'Item '.($state['item_number'] ?? '').' · '.($state['description'] ?? ''))
                ->schema([
                    Placeholder::make('nf_info')
                        ->hiddenLabel()
                        ->content(function (?PurchaseInvoiceItem $record) {
                            if (! $record) {
                                return '';
                            }

                            $qty = rtrim(rtrim(number_format((float) $record->quantity, 4, ',', '.'), '0'), ',');
                            $parts = array_filter([
                                "Na nota: <b>{$qty} ".e($record->unit ?: 'UN').'</b> × '.self::money($record->unit_price),
                                'custo com impostos e despesas: <b>'.self::money($record->total_cost).'</b>',
                                $record->ean ? 'EAN '.e($record->ean) : null,
                                $record->ean_unit && $record->ean_unit !== $record->ean ? 'EAN da unidade '.e($record->ean_unit) : null,
                                $record->supplier_code ? 'cód. fornecedor '.e($record->supplier_code) : null,
                                $record->match_source ? '<span style="color:#10b981">'.match ($record->match_source) {
                                    'memory' => 'vinculado como na última nota',
                                    'ean_unit' => 'achado pelo EAN da unidade',
                                    default => 'achado pelo EAN',
                                }.'</span>' : null,
                            ]);

                            return new HtmlString('<span style="font-size:13px">'.implode(' · ', $parts).'</span>');
                        }),
                    Grid::make(4)->schema([
                        Select::make('action')
                            ->label('O que fazer')
                            ->options(PurchaseInvoiceItem::actionLabels())
                            ->selectablePlaceholder(false)
                            ->live()
                            ->required(),
                        Select::make('product_id')
                            ->label('Produto')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search) => Product::where('company_id', Filament::getTenant()->id)
                                ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('barcode', 'like', "{$search}%"))
                                ->orderBy('name')->limit(30)->pluck('name', 'id'))
                            ->getOptionLabelUsing(fn ($value) => Product::where('company_id', Filament::getTenant()->id)->whereKey($value)->value('name'))
                            ->visible(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_LINK)
                            ->required(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_LINK)
                            ->columnSpan(2),
                        TextInput::make('sale_price')
                            ->label('Preço de venda')
                            ->prefix('R$')
                            ->numeric()
                            ->minValue(0.01)
                            ->visible(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_CREATE)
                            ->required(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_CREATE)
                            ->helperText(function (Get $get, ?PurchaseInvoiceItem $record) {
                                $units = (float) ($record?->quantity ?? 0) * max(1, (int) $get('units_per_package'));
                                $cost = $units > 0 ? (float) $record->total_cost / $units : 0;

                                return $cost > 0 ? 'Custo '.self::money($cost).' · com 30% de margem: '.self::money($cost * 1.3) : null;
                            })
                            ->columnSpan(2),
                        TextInput::make('units_per_package')
                            ->label('Unidades por embalagem')
                            ->helperText('Ex.: caixa com 12 → 12')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->live(onBlur: true)
                            ->hidden(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_IGNORE)
                            ->required(),
                        Placeholder::make('stock_preview')
                            ->label('Entra no estoque')
                            ->hidden(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_IGNORE)
                            ->content(function (Get $get, ?PurchaseInvoiceItem $record) {
                                $units = round((float) ($record?->quantity ?? 0) * max(1, (int) $get('units_per_package')), 3);
                                $cost = $units > 0 ? (float) $record->total_cost / $units : 0;
                                $isKg = strtoupper((string) $record?->unit) === 'KG' && (int) $get('units_per_package') === 1;

                                return $isKg
                                    ? new HtmlString('<b>'.Product::quantityLabel($units, 'kg').'</b> · custo '.self::money($cost).' o kg')
                                    : new HtmlString('<b>'.Product::quantityLabel($units, 'un').' un.</b> · custo '.self::money($cost).' cada');
                            }),
                    ]),
                    Grid::make(4)->schema([
                        TextInput::make('batch_code')
                            ->label('Lote')
                            ->maxLength(40)
                            ->placeholder('Opcional'),
                        DatePicker::make('expires_at')
                            ->label('Validade')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->minDate(today()->subYear())
                            ->helperText(fn (Get $get) => self::tracksExpiry($get) ? 'Este produto controla validade.' : 'Preencha para controlar a validade deste produto.'),
                    ])->hidden(fn (Get $get) => $get('action') === PurchaseInvoiceItem::ACTION_IGNORE),
                ])
                ->disabled(fn (?PurchaseInvoice $record) => $record?->isConfirmed()),
        ]);
    }

    private static function tracksExpiry(Get $get): bool
    {
        return $get('action') === PurchaseInvoiceItem::ACTION_LINK && $get('product_id')
            && (bool) Product::where('company_id', Filament::getTenant()->id)->whereKey($get('product_id'))->value('tracks_expiry');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('items'))
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Nota')->searchable()
                    ->description(fn (PurchaseInvoice $r) => $r->series ? "série {$r->series}" : null),
                Tables\Columns\TextColumn::make('issuer_name')->label('Fornecedor')->searchable()->wrap()
                    ->description(fn (PurchaseInvoice $r) => PurchaseInvoice::formatDocument($r->issuer_document)),
                Tables\Columns\TextColumn::make('issued_at')->label('Emissão')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('items_count')->label('Itens'),
                Tables\Columns\TextColumn::make('total_amount')->label('Total')->money('BRL'),
                Tables\Columns\TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn ($state) => $state === PurchaseInvoice::STATUS_CONFIRMED ? 'Entrada feita' : 'Aguardando conferência')
                    ->color(fn ($state) => $state === PurchaseInvoice::STATUS_CONFIRMED ? 'success' : 'warning'),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                Actions\EditAction::make()
                    ->label(fn (PurchaseInvoice $r) => $r->isConfirmed() ? 'Ver' : 'Conferir')
                    ->icon(fn (PurchaseInvoice $r) => $r->isConfirmed() ? 'heroicon-o-eye' : 'heroicon-o-clipboard-document-check'),
                Actions\DeleteAction::make()
                    ->label('Descartar')
                    ->visible(fn (PurchaseInvoice $r) => ! $r->isConfirmed()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPurchaseInvoices::route('/'),
            'edit' => Pages\EditPurchaseInvoice::route('/{record}/conferir'),
        ];
    }
}
