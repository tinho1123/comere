<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\StockBatchResource;
use App\Models\Product;
use App\Models\StockBatch;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

/** Dashboard: o que venceu ou vence nos próximos dias (#97). */
class ExpiringBatchesWidget extends BaseWidget
{
    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        $company = Filament::getTenant();

        return (bool) $company?->isRetail()
            && Product::where('company_id', $company->id)->where('tracks_expiry', true)->exists();
    }

    public function table(Table $table): Table
    {
        $days = StockBatchResource::alertDays();

        return $table
            ->heading("Validade: vencidos e vencendo em {$days} dias")
            ->query(
                StockBatch::query()
                    ->where('company_id', Filament::getTenant()->id)
                    ->available()
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<=', today()->addDays($days)->toDateString())
                    ->whereHas('product', fn ($q) => $q->where('tracks_expiry', true))
                    ->with('product:id,name,unit_type')
                    ->orderBy('expires_at')
                    ->limit(10)
            )
            ->paginated(false)
            ->emptyStateHeading('Nada vencendo')
            ->emptyStateDescription("Nenhum lote vence nos próximos {$days} dias.")
            ->columns([
                TextColumn::make('product.name')->label('Produto')->wrap(),
                TextColumn::make('expires_at')->label('Validade')->date('d/m/Y')
                    ->description(fn (StockBatch $r) => StockBatchResource::expiryText($r))
                    ->color(fn (StockBatch $r) => $r->isExpired() ? 'danger' : 'warning'),
                TextColumn::make('batch_code')->label('Lote')->placeholder('—'),
                TextColumn::make('quantity')->label('Saldo')
                    ->formatStateUsing(fn ($state, StockBatch $r) => Product::quantityLabel($state, $r->product?->unit_type)),
            ])
            ->headerActions([
                Action::make('all')->label('Ver todos')->url(StockBatchResource::getUrl())->link(),
            ]);
    }
}
