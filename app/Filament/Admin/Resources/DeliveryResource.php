<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\DeliveryResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverCompany;
use BackedEnum;
use Filament\Actions;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;

class DeliveryResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = Delivery::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?string $navigationLabel = 'Entregas';

    protected static ?string $modelLabel = 'Entrega';

    protected static ?string $pluralModelLabel = 'Entregas';

    public static function getNavigationGroup(): ?string
    {
        return 'Vendas';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Observações')
                ->schema([
                    Forms\Components\TextInput::make('notes')
                        ->label('Observações'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $companyId = Filament::getTenant()->id;

        return $table
            ->modifyQueryUsing(fn ($query) => $query
                ->where('deliveries.company_id', $companyId)
                ->with(['driver', 'order'])
            )
            ->columns([
                Tables\Columns\TextColumn::make('order.uuid')
                    ->label('Pedido')
                    ->formatStateUsing(fn ($state) => '#'.strtoupper(substr($state, 0, 8)))
                    ->searchable(),

                Tables\Columns\TextColumn::make('driver.name')
                    ->label('Motorista')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\BadgeColumn::make('driver.vehicle_type')
                    ->label('Veículo')
                    ->colors([
                        'warning' => Driver::VEHICLE_MOTOBOY,
                        'info' => Driver::VEHICLE_CAR,
                    ])
                    ->formatStateUsing(fn ($state) => match ($state) {
                        Driver::VEHICLE_MOTOBOY => 'Motoboy',
                        Driver::VEHICLE_CAR => 'Carro',
                        default => $state,
                    }),

                Tables\Columns\BadgeColumn::make('status')
                    ->label('Status')
                    ->colors([
                        'primary' => Delivery::STATUS_DISPATCHED,
                        'success' => Delivery::STATUS_DELIVERED,
                        'danger' => Delivery::STATUS_FAILED,
                    ])
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        Delivery::STATUS_DISPATCHED => 'Em rota',
                        Delivery::STATUS_DELIVERED => 'Entregue',
                        Delivery::STATUS_FAILED => 'Falhou',
                        default => $state,
                    }),

                Tables\Columns\TextColumn::make('pickup_code')
                    ->label('Código de retirada')
                    ->formatStateUsing(fn (Delivery $record): string => $record->isPickedUp() ? 'Retirado' : $record->pickup_code)
                    ->badge()
                    ->color(fn (Delivery $record): string => $record->isPickedUp() ? 'gray' : 'warning')
                    ->copyable(fn (Delivery $record): bool => ! $record->isPickedUp())
                    ->copyMessage('Código copiado!')
                    ->visible(fn (?Delivery $record): bool => ! $record || $record->status === Delivery::STATUS_DISPATCHED),

                Tables\Columns\TextColumn::make('driver_fee')
                    ->label('Valor entrega')
                    ->money('BRL'),

                Tables\Columns\TextColumn::make('is_paid')
                    ->label('Pago')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Pago' : 'Pendente')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),

                Tables\Columns\TextColumn::make('payment_collected')
                    ->label('Cliente pagou')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Sim' : 'Não')
                    ->color(fn (bool $state): string => $state ? 'success' : 'gray'),

                Tables\Columns\TextColumn::make('dispatched_at')
                    ->label('Despachado em')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),

                Tables\Columns\TextColumn::make('delivered_at')
                    ->label('Entregue em')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->defaultSort('dispatched_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        Delivery::STATUS_DISPATCHED => 'Em rota',
                        Delivery::STATUS_DELIVERED => 'Entregue',
                        Delivery::STATUS_FAILED => 'Falhou',
                    ]),

                Tables\Filters\SelectFilter::make('driver_id')
                    ->label('Motorista')
                    ->options(
                        DriverCompany::where('company_id', $companyId)
                            ->where('status', Driver::LINK_ACCEPTED)
                            ->whereHas('driver', fn ($q) => $q->where('is_active', true))
                            ->with('driver')
                            ->get()
                            ->pluck('driver.name', 'driver.id')
                    ),

                Tables\Filters\TernaryFilter::make('is_paid')
                    ->label('Pagamento')
                    ->trueLabel('Pago')
                    ->falseLabel('Pendente'),
            ])
            ->actions([
                Actions\Action::make('tracking_link')
                    ->label('Link de rastreio')
                    ->icon('heroicon-o-map-pin')
                    ->color('gray')
                    ->visible(fn (Delivery $record): bool => $record->status === Delivery::STATUS_DISPATCHED)
                    ->url(fn (Delivery $record): string => $record->trackingUrl())
                    ->openUrlInNewTab(),

                Actions\Action::make('mark_delivered')
                    ->label('Marcar entregue')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Delivery $record): bool => $record->status === Delivery::STATUS_DISPATCHED)
                    ->requiresConfirmation()
                    ->action(function (Delivery $record): void {
                        $record->update([
                            'status' => Delivery::STATUS_DELIVERED,
                            'delivered_at' => now(),
                        ]);
                        $record->order->deliver();

                        Notification::make()
                            ->success()
                            ->title('Entrega concluída!')
                            ->send();
                    }),

                Actions\Action::make('mark_failed')
                    ->label('Falhou')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Delivery $record): bool => $record->status === Delivery::STATUS_DISPATCHED)
                    ->requiresConfirmation()
                    ->action(function (Delivery $record): void {
                        $record->update(['status' => Delivery::STATUS_FAILED]);

                        Notification::make()
                            ->warning()
                            ->title('Entrega marcada como falha.')
                            ->send();
                    }),

                Actions\Action::make('mark_paid')
                    ->label('Marcar pago')
                    ->icon('heroicon-o-banknotes')
                    ->color('info')
                    ->visible(fn (Delivery $record): bool => $record->status === Delivery::STATUS_DELIVERED && ! $record->is_paid)
                    ->requiresConfirmation()
                    ->action(fn (Delivery $record) => $record->update(['is_paid' => true])),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    Actions\BulkAction::make('bulk_mark_paid')
                        ->label('Marcar como pago')
                        ->icon('heroicon-o-banknotes')
                        ->color('success')
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => $records->each->update(['is_paid' => true])),
                ]),
            ])
            ->emptyStateHeading('Nenhuma entrega registrada')
            ->emptyStateDescription('Entregas aparecem aqui quando um pedido online é despachado.')
            ->emptyStateIcon('heroicon-o-map-pin');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDeliveries::route('/'),
        ];
    }
}
