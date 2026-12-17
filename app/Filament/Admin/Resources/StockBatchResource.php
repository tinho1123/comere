<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\StockBatchResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\Product;
use App\Models\StockBatch;
use App\Services\Stock\StockBatchService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Validades (#97): lotes com saldo, do que vence primeiro ao último,
 * com a perda por vencimento a um clique.
 */
class StockBatchResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = StockBatch::class;

    protected static ?string $slug = 'validades';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationLabel = 'Validades';

    protected static ?string $modelLabel = 'lote';

    protected static ?string $pluralModelLabel = 'Validades';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 5;

    public static function getNavigationGroup(): ?string
    {
        return 'Estoque';
    }

    public static function canAccessScreen(): bool
    {
        return (bool) Filament::getTenant()?->isRetail();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function alertDays(): int
    {
        return max(1, (int) (Filament::getTenant()?->retailSettings()->get('expiry_alert_days') ?? 7));
    }

    public static function getNavigationBadge(): ?string
    {
        $count = StockBatch::where('company_id', Filament::getTenant()?->id)
            ->available()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', today()->addDays(self::alertDays())->toDateString())
            ->whereHas('product', fn ($q) => $q->where('tracks_expiry', true))
            ->count();

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('company_id', Filament::getTenant()->id)
            ->whereHas('product', fn ($q) => $q->where('tracks_expiry', true));
    }

    public static function table(Table $table): Table
    {
        return self::batchTable($table);
    }

    public static function batchTable(Table $table, bool $withProduct = true): Table
    {
        $days = self::alertDays();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('product:id,name,unit_type')->orderByRaw('expires_at IS NULL')->orderBy('expires_at')->orderBy('id'))
            ->emptyStateHeading('Nenhum lote')
            ->emptyStateDescription('Marque "Controla validade" no cadastro dos perecíveis. As entradas por nota viram lotes e você informa a validade na conferência.')
            ->columns(array_values(array_filter([
                $withProduct ? Tables\Columns\TextColumn::make('product.name')->label('Produto')->searchable()->wrap() : null,
                Tables\Columns\TextColumn::make('expires_at')->label('Validade')->date('d/m/Y')->sortable()
                    ->placeholder('Sem validade')
                    ->description(fn (StockBatch $r) => self::expiryText($r))
                    ->color(fn (StockBatch $r) => match (true) {
                        $r->expires_at === null => 'gray',
                        $r->isExpired() => 'danger',
                        $r->daysToExpire() <= $days => 'warning',
                        default => null,
                    }),
                Tables\Columns\TextColumn::make('batch_code')->label('Lote')->placeholder('—'),
                Tables\Columns\TextColumn::make('quantity')->label('Saldo')
                    ->formatStateUsing(fn ($state, StockBatch $r) => Product::quantityLabel($state, $r->product?->unit_type))
                    ->description(fn (StockBatch $r) => 'de '.Product::quantityLabel($r->quantity_initial, $r->product?->unit_type)),
                Tables\Columns\TextColumn::make('value')->label('Valor em estoque')
                    ->state(fn (StockBatch $r) => $r->unit_cost !== null ? round((float) $r->unit_cost * (float) $r->quantity, 2) : null)
                    ->money('BRL')->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')->label('Entrada')->date('d/m/Y')->toggleable(isToggledHiddenByDefault: true),
            ])))
            ->filters([
                Tables\Filters\Filter::make('situation')
                    ->schema([
                        Select::make('value')
                            ->label('Situação')
                            ->default('alert')
                            ->selectablePlaceholder(false)
                            ->options([
                                'alert' => "Vencidos e vencendo em {$days} dias",
                                'expired' => 'Só vencidos',
                                'available' => 'Todos com saldo',
                                'all' => 'Todos (inclusive zerados)',
                            ]),
                    ])
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? 'alert') {
                        'expired' => $query->available()->where('expires_at', '<', today()->toDateString()),
                        'available' => $query->available(),
                        'all' => $query,
                        default => $query->available()->whereNotNull('expires_at')->where('expires_at', '<=', today()->addDays($days)->toDateString()),
                    })
                    ->indicateUsing(fn (array $data) => match ($data['value'] ?? 'alert') {
                        'expired' => 'Só vencidos',
                        'available' => 'Com saldo',
                        'all' => null,
                        default => "Vencendo em até {$days} dias",
                    }),
            ])
            ->recordActions([
                Action::make('loss')
                    ->label('Registrar perda')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (StockBatch $r) => (float) $r->quantity > 0)
                    ->modalDescription(fn (StockBatch $r) => $r->product?->name.' · '.app(StockBatchService::class)->describe($r))
                    ->schema(fn (StockBatch $r) => [
                        TextInput::make('quantity')->label('Quantidade perdida')->numeric()
                            ->default(fn () => (float) $r->quantity)
                            ->minValue(0.001)->maxValue((float) $r->quantity)->required()
                            ->suffix($r->product?->isWeighed() ? 'kg' : 'un'),
                        Textarea::make('notes')->label('Observação')->rows(2),
                    ])
                    ->action(function (StockBatch $r, array $data) {
                        $quantity = round((float) $data['quantity'], 3);

                        if (! $r->product?->isWeighed() && fmod($quantity, 1.0) !== 0.0) {
                            Notification::make()->title('Produto vendido por unidade: a quantidade tem que ser inteira.')->danger()->send();

                            return;
                        }

                        app(StockBatchService::class)->registerLoss($r, $quantity, $r->isExpired() ? 'vencido' : 'outro', filled($data['notes'] ?? null) ? $data['notes'] : null);
                        Notification::make()->title('Perda registrada e estoque baixado')->success()->send();
                    }),
            ]);
    }

    public static function expiryText(StockBatch $batch): ?string
    {
        $days = $batch->daysToExpire();

        return match (true) {
            $days === null => null,
            $days < 0 => 'vencido há '.abs($days).' dia'.(abs($days) === 1 ? '' : 's'),
            $days === 0 => 'vence hoje',
            $days === 1 => 'vence amanhã',
            default => "vence em {$days} dias",
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListStockBatches::route('/'),
        ];
    }
}
