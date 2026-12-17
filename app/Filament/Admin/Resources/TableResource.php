<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\TableResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\Client;
use App\Models\Table as TableModel;
use App\Models\TableSession;
use App\Models\TableSessionItem;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;

class TableResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = TableModel::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?string $navigationLabel = 'Mesas';

    protected static ?string $modelLabel = 'Mesa';

    protected static ?string $pluralModelLabel = 'Mesas';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Mesas';
    }

    /**
     * Loja do módulo Varejo (mercadinho) pode esconder as mesas do menu.
     */
    public static function shouldRegisterNavigation(): bool
    {
        $tenant = Filament::getTenant();

        return ! ($tenant?->isRetail() && $tenant->retailSettings()->bool('hide_restaurant_modules'));
    }

    protected static function pendingItemsCount(): int
    {
        $tenant = filament()->getTenant();

        return TableSessionItem::where('is_delivered', false)
            ->whereHas('session', fn ($query) => $query->where('company_id', $tenant->id)->where('status', 'open'))
            ->count();
    }

    public static function getNavigationBadge(): ?string
    {
        try {
            $pending = static::pendingItemsCount();

            if ($pending > 0) {
                return (string) $pending;
            }

            $tenant = filament()->getTenant();
            $count = TableSession::where('company_id', $tenant->id)
                ->where('status', 'open')
                ->count();

            return $count > 0 ? (string) $count : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function getNavigationBadgeColor(): ?string
    {
        try {
            return static::pendingItemsCount() > 0 ? 'danger' : 'warning';
        } catch (\Throwable) {
            return 'warning';
        }
    }

    public static function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Dados da Mesa')
                ->schema([
                    TextInput::make('name')
                        ->label('Nome da Mesa')
                        ->placeholder('ex: Mesa 1, Mesa VIP, Balcão...')
                        ->required()
                        ->maxLength(100)
                        ->extraAttributes(['data-tour' => 'mesa-nome']),

                    TextInput::make('seats')
                        ->label('Capacidade (lugares)')
                        ->numeric()
                        ->minValue(1)
                        ->placeholder('ex: 4'),

                    Toggle::make('is_active')
                        ->label('Ativa')
                        ->default(true),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->poll('10s')
            ->modifyQueryUsing(fn ($query) => $query->with('activeSession.client', 'activeSession.items'))
            ->columns([
                TextColumn::make('name')
                    ->label('Mesa')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('seats')
                    ->label('Lugares')
                    ->alignCenter()
                    ->placeholder('—'),

                IconColumn::make('is_active')
                    ->label('Ativa')
                    ->boolean()
                    ->alignCenter(),

                TextColumn::make('status_display')
                    ->label('Status')
                    ->badge()
                    ->getStateUsing(fn (TableModel $record): string => $record->activeSession ? 'occupied' : 'free')
                    ->color(fn (string $state): string => $state === 'occupied' ? 'warning' : 'success')
                    ->formatStateUsing(fn (string $state): string => $state === 'occupied' ? 'Ocupada' : 'Livre'),

                TextColumn::make('client_display')
                    ->label('Cliente')
                    ->icon(fn (TableModel $record): ?string => $record->activeSession ? 'heroicon-o-user' : null)
                    ->getStateUsing(fn (TableModel $record): string => $record->activeSession
                        ? $record->activeSession->client_display_name
                        : '—'),

                TextColumn::make('pending_items')
                    ->label('Pedido')
                    ->badge()
                    ->color('danger')
                    ->placeholder('—')
                    ->getStateUsing(function (TableModel $record): ?string {
                        $pending = $record->activeSession?->pending_items_count ?? 0;

                        return $pending > 0 ? $pending.' pendente(s)' : null;
                    }),
            ])
            ->actions([
                ActionGroup::make([
                    Action::make('open_session')
                        ->label('Abrir Mesa')
                        ->icon('heroicon-o-play')
                        ->color('success')
                        ->visible(fn (TableModel $record): bool => $record->is_active && $record->activeSession === null)
                        ->form([
                            Select::make('client_id')
                                ->label('Cliente cadastrado')
                                ->options(function (): array {
                                    $company = filament()->getTenant();

                                    return Client::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
                                        ->get()
                                        ->mapWithKeys(fn ($c) => [$c->id => $c->name.' — '.$c->document_number])
                                        ->toArray();
                                })
                                ->searchable()
                                ->placeholder('Selecionar cliente cadastrado'),

                            TextInput::make('guest_name')
                                ->label('Nome do cliente')
                                ->placeholder('ex: João Silva')
                                ->helperText('Preencha se o cliente não estiver cadastrado'),

                            Textarea::make('notes')
                                ->label('Observações')
                                ->rows(2),
                        ])
                        ->action(function (TableModel $record, array $data): void {
                            $session = TableSession::create([
                                'uuid' => str()->uuid(),
                                'company_id' => $record->company_id,
                                'table_id' => $record->id,
                                'client_id' => $data['client_id'] ?? null,
                                'guest_name' => $data['guest_name'] ?? null,
                                'status' => 'open',
                                'opened_at' => now(),
                                'total_amount' => 0,
                                'notes' => $data['notes'] ?? null,
                            ]);

                            Notification::make()
                                ->title('Mesa aberta!')
                                ->success()
                                ->send();

                            redirect(TableSessionResource::getUrl('view', ['record' => $session->uuid]));
                        }),

                    Action::make('view_session')
                        ->label('Ver Sessão')
                        ->icon('heroicon-o-eye')
                        ->color('warning')
                        ->visible(fn (TableModel $record): bool => $record->activeSession !== null)
                        ->url(fn (TableModel $record): string => TableSessionResource::getUrl('view', [
                            'record' => $record->activeSession->uuid,
                        ])),

                    Action::make('qr_code')
                        ->label('QR Code')
                        ->icon('heroicon-o-qr-code')
                        ->color('gray')
                        ->modalHeading(fn (TableModel $record): string => 'QR Code — '.$record->name)
                        ->modalContent(fn (TableModel $record): View => view(
                            'filament.resources.table.qr-modal',
                            [
                                'record' => $record,
                                'url' => route('table.show', $record->uuid),
                            ]
                        ))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Fechar'),

                    EditAction::make()
                        ->label('Editar'),

                    DeleteAction::make()
                        ->label('Excluir')
                        ->visible(fn (TableModel $record): bool => $record->activeSession === null),
                ]),
            ])
            ->headerActions([
                Action::make('create')
                    ->label('Nova Mesa')
                    ->icon('heroicon-o-plus')
                    ->url(static::getUrl('create'))
                    ->extraAttributes(['data-tour' => 'mesa-criar']),
            ])
            ->emptyStateHeading('Nenhuma mesa cadastrada')
            ->emptyStateDescription('Cadastre uma mesa para começar a receber pedidos via QR Code.')
            ->emptyStateIcon('heroicon-o-table-cells');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTables::route('/'),
            'create' => Pages\CreateTable::route('/create'),
            'edit' => Pages\EditTable::route('/{record}/edit'),
        ];
    }
}
