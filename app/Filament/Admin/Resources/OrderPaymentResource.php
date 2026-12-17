<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\OrderPaymentResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\Order;
use App\Models\OrderPayment;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Conferência de cartão e Pix com o extrato da maquininha/banco:
 * cada recebimento com bandeira, NSU, autorização e identificador do Pix.
 */
class OrderPaymentResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = OrderPayment::class;

    protected static ?string $slug = 'conferencia-de-pagamentos';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'Conferência cartão/Pix';

    protected static ?string $modelLabel = 'pagamento';

    protected static ?string $pluralModelLabel = 'Conferência de cartão e Pix';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 4;

    public static function getNavigationGroup(): ?string
    {
        return 'Varejo';
    }

    public static function canAccessScreen(): bool
    {
        return (bool) Filament::getTenant()?->isRetail();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('company_id', Filament::getTenant()->id)
            ->whereIn('method', [Order::PAYMENT_CREDIT, Order::PAYMENT_DEBIT, Order::PAYMENT_PIX])
            ->whereHas('order', fn ($q) => $q->where('status', '!=', Order::STATUS_CANCELLED))
            ->with('order:id,created_at');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Data')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('order_id')->label('Venda')->prefix('#')->searchable(),
                Tables\Columns\TextColumn::make('method')->label('Forma')->badge()
                    ->formatStateUsing(fn (string $state) => Order::paymentOptions()[$state] ?? $state),
                Tables\Columns\TextColumn::make('card_brand')->label('Bandeira')
                    ->formatStateUsing(fn (?string $state) => OrderPayment::brandOptions()[$state] ?? $state)
                    ->placeholder('—'),
                Tables\Columns\TextColumn::make('nsu')->label('NSU/DOC')->searchable()->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('authorization_code')->label('Autorização')->searchable()->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('pix_txid')->label('Identificador Pix')->searchable()->copyable()->placeholder('—'),
                Tables\Columns\TextColumn::make('amount')->label('Valor')->money('BRL')
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->money('BRL')->label('Total')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('method')->label('Forma')->options([
                    Order::PAYMENT_CREDIT => 'Crédito', Order::PAYMENT_DEBIT => 'Débito', Order::PAYMENT_PIX => 'Pix',
                ]),
                Tables\Filters\SelectFilter::make('card_brand')->label('Bandeira')->options(OrderPayment::brandOptions()),
                Tables\Filters\Filter::make('day')
                    ->schema([DatePicker::make('day')->label('Dia')->native(false)->displayFormat('d/m/Y')->default(today())])
                    ->query(fn (Builder $query, array $data) => $data['day'] ? $query->whereDate('created_at', Carbon::parse($data['day'])->toDateString()) : $query)
                    ->indicateUsing(fn (array $data) => $data['day'] ? 'Dia '.Carbon::parse($data['day'])->format('d/m/Y') : null),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListOrderPayments::route('/'),
        ];
    }
}
