<?php

namespace App\Filament\Admin\Resources\ProductResource\RelationManagers;

use App\Filament\Admin\Resources\StockBatchResource;
use App\Models\Product;
use App\Services\Stock\StockBatchService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Aba "Lotes / validade" no cadastro do produto. */
class BatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'batches';

    protected static ?string $title = 'Lotes e validade';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Product && $ownerRecord->tracks_expiry;
    }

    public function table(Table $table): Table
    {
        return StockBatchResource::batchTable($table, withProduct: false)
            ->heading(function () {
                /** @var Product $product */
                $product = $this->getOwnerRecord();
                $inBatches = (float) $product->batches()->available()->sum('quantity');
                $untracked = round((float) $product->quantity - $inBatches, 3);

                return 'Estoque: '.$product->formatQuantity()
                    .($untracked > 0 ? ' · '.Product::quantityLabel($untracked, $product->unit_type).' sem lote (anterior ao controle)' : '');
            })
            ->headerActions([
                self::entryAction(fn () => $this->getOwnerRecord()),
            ]);
    }

    /**
     * "Registrar lote": cria o lote e, se marcado, soma ao estoque.
     * Sem $product, o formulário pede o produto.
     */
    public static function entryAction(?callable $product = null): Action
    {
        return Action::make('add_batch')
            ->label('Registrar lote')
            ->icon('heroicon-o-plus')
            ->modalHeading('Registrar lote com validade')
            ->schema(array_values(array_filter([
                $product ? null : Select::make('product_id')
                    ->label('Produto')
                    ->searchable()
                    ->required()
                    ->getSearchResultsUsing(fn (string $search) => Product::where('company_id', Filament::getTenant()->id)
                        ->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('barcode', 'like', "{$search}%"))
                        ->orderBy('name')->limit(30)->pluck('name', 'id'))
                    ->getOptionLabelUsing(fn ($value) => Product::where('company_id', Filament::getTenant()->id)->whereKey($value)->value('name')),
                TextInput::make('quantity')->label('Quantidade')->numeric()->minValue(0.001)->required(),
                DatePicker::make('expires_at')->label('Validade')->native(false)->displayFormat('d/m/Y')->required(),
                TextInput::make('batch_code')->label('Lote')->maxLength(40)->placeholder('Opcional'),
                Toggle::make('add_to_stock')
                    ->label('Somar ao estoque')
                    ->helperText('Desmarque para só informar a validade do que já está no estoque.')
                    ->default(true),
            ])))
            ->action(function (array $data) use ($product) {
                /** @var Product $record */
                $record = $product
                    ? $product()
                    : Product::where('company_id', Filament::getTenant()->id)->findOrFail($data['product_id']);
                $quantity = round((float) $data['quantity'], 3);

                if (! $record->isWeighed() && fmod($quantity, 1.0) !== 0.0) {
                    Notification::make()->title('Produto vendido por unidade: a quantidade tem que ser inteira.')->danger()->send();

                    return;
                }

                if (! $data['add_to_stock']) {
                    $inBatches = (float) $record->batches()->available()->sum('quantity');

                    if ($inBatches + $quantity > (float) $record->quantity + 0.0005) {
                        Notification::make()->title('Mais do que o estoque sem lote')->body('Marque "Somar ao estoque" se for mercadoria nova.')->danger()->send();

                        return;
                    }
                } else {
                    Product::restoreStock($record->id, $quantity);
                }

                $record->forceFill(['tracks_expiry' => true])->save();
                app(StockBatchService::class)->receive($record, $quantity, Carbon::parse($data['expires_at']), $data['batch_code'] ?? null, $record->cost !== null ? (float) $record->cost : null);

                Notification::make()->title('Lote registrado')->success()->send();
            });
    }
}
