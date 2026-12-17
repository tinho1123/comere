<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\CashRegisterSessionResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\Order;
use BackedEnum;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Histórico dos turnos de caixa do PDV (módulo Varejo), com a conferência
 * de cada fechamento.
 */
class CashRegisterSessionResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = CashRegisterSession::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-banknotes';

    protected static ?string $navigationLabel = 'Caixas';

    protected static ?string $modelLabel = 'Caixa';

    protected static ?string $pluralModelLabel = 'Caixas';

    protected static ?int $navigationSort = 2;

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
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id);
    }

    public static function infolist(Schema $schema): Schema
    {
        $money = fn ($state) => 'R$ '.number_format((float) $state, 2, ',', '.');

        return $schema->columns(1)->schema([
            Section::make('Turno')
                ->schema([
                    TextEntry::make('user.name')->label('Operador')->placeholder('—'),
                    TextEntry::make('status')->label('Situação')->badge()
                        ->formatStateUsing(fn ($state) => $state === CashRegisterSession::STATUS_OPEN ? 'Aberto' : 'Fechado')
                        ->color(fn ($state) => $state === CashRegisterSession::STATUS_OPEN ? 'success' : 'gray'),
                    TextEntry::make('opened_at')->label('Abertura')->dateTime('d/m/Y H:i'),
                    TextEntry::make('closed_at')->label('Fechamento')->dateTime('d/m/Y H:i')->placeholder('—'),
                ])->columns(4),
            Section::make('Vendas por forma de pagamento')
                ->schema(fn (CashRegisterSession $record) => collect(Order::paymentOptions())
                    ->map(fn ($label, $key) => TextEntry::make("totals_by_payment_method.{$key}")
                        ->label($label)
                        ->state(fn () => ($record->totals_by_payment_method ?? [])[$key] ?? 0)
                        ->formatStateUsing($money))
                    ->values()
                    ->all())
                ->columns(3),
            Section::make('Conferência do dinheiro')
                ->schema([
                    Grid::make(3)->schema([
                        TextEntry::make('opening_amount')->label('Troco inicial')->formatStateUsing($money),
                        TextEntry::make('supplies_amount')->label('Suprimentos')->formatStateUsing($money),
                        TextEntry::make('withdrawals_amount')->label('Sangrias')->formatStateUsing($money),
                        TextEntry::make('expected_cash_amount')->label('Esperado na gaveta')->formatStateUsing($money)->placeholder('—'),
                        TextEntry::make('counted_cash_amount')->label('Contado')->formatStateUsing($money)->placeholder('—'),
                        TextEntry::make('difference_amount')->label('Diferença')->placeholder('—')
                            ->formatStateUsing($money)
                            ->color(fn ($state) => abs((float) $state) < 0.01 ? 'success' : 'danger'),
                    ]),
                    TextEntry::make('closing_notes')->label('Observação')->placeholder('—'),
                ]),
            Section::make('Sangrias, suprimentos e cancelamentos')
                ->schema([
                    TextEntry::make('movements_list')
                        ->hiddenLabel()
                        ->state(fn (CashRegisterSession $record) => $record->movements()->with('user')->oldest()->get()
                            ->map(fn (CashMovement $m) => $m->created_at->format('H:i').' · '.CashMovement::typeLabels()[$m->type].' de '.$money($m->amount)
                                .($m->reason ? ' — '.$m->reason : '').($m->user ? ' ('.$m->user->name.')' : ''))
                            ->merge($record->orders()->where('status', Order::STATUS_CANCELLED)->oldest('cancelled_at')->get()
                                ->map(fn (Order $o) => $o->cancelled_at?->format('H:i').' · Venda #'.$o->id.' cancelada ('.$money($o->total_amount).')'
                                    .($o->cancellation_reason ? ' — '.$o->cancellation_reason : '')))
                            ->all())
                        ->listWithLineBreaks()
                        ->placeholder('Nenhum movimento neste caixa.'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                Tables\Columns\TextColumn::make('opened_at')->label('Abertura')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('user.name')->label('Operador')->placeholder('—'),
                Tables\Columns\TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn ($state) => $state === CashRegisterSession::STATUS_OPEN ? 'Aberto' : 'Fechado')
                    ->color(fn ($state) => $state === CashRegisterSession::STATUS_OPEN ? 'success' : 'gray'),
                Tables\Columns\TextColumn::make('sales_count')->label('Vendas')
                    ->state(fn (CashRegisterSession $r) => $r->isOpen() ? $r->orders()->where('status', '!=', Order::STATUS_CANCELLED)->count() : $r->sales_count),
                Tables\Columns\TextColumn::make('total')->label('Total vendido')
                    ->state(fn (CashRegisterSession $r) => $r->isOpen()
                        ? (float) $r->orders()->where('status', '!=', Order::STATUS_CANCELLED)->sum('total_amount')
                        : array_sum($r->totals_by_payment_method ?? []))
                    ->money('BRL'),
                Tables\Columns\TextColumn::make('difference_amount')->label('Diferença')->money('BRL')->placeholder('—')
                    ->color(fn ($state) => $state === null ? null : (abs((float) $state) < 0.01 ? 'success' : 'danger')),
                Tables\Columns\TextColumn::make('closed_at')->label('Fechamento')->dateTime('d/m/Y H:i')->placeholder('Em aberto')->sortable(),
            ])
            ->defaultSort('opened_at', 'desc')
            ->recordActions([
                Actions\ViewAction::make()->label('Ver conferência')->modalWidth('4xl'),
                Actions\Action::make('print')
                    ->label(fn (CashRegisterSession $record) => $record->isOpen() ? 'Leitura parcial' : 'Imprimir')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->url(fn (CashRegisterSession $record) => route('admin.pos.register.report', ['company' => Filament::getTenant()->uuid, 'session' => $record->uuid]))
                    ->openUrlInNewTab(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCashRegisterSessions::route('/'),
        ];
    }
}
