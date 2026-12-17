<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\FiscalDocumentResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\FiscalDocument;
use App\Services\Fiscal\NfceService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Notas fiscais do consumidor emitidas pelo PDV: acompanhar, reenviar,
 * cancelar e baixar os XMLs para o contador.
 */
class FiscalDocumentResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = FiscalDocument::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationLabel = 'Notas Fiscais (NFC-e)';

    protected static ?string $modelLabel = 'NFC-e';

    protected static ?string $pluralModelLabel = 'Notas Fiscais (NFC-e)';

    protected static ?int $navigationSort = 3;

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

    public static function getNavigationBadge(): ?string
    {
        $count = FiscalDocument::where('company_id', Filament::getTenant()?->id)
            ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_PENDING])
            ->count();

        return $count ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id)->with('order');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('number')->label('Nº')->sortable()
                    ->description(fn (FiscalDocument $r) => 'Série '.$r->series),
                Tables\Columns\TextColumn::make('order_id')->label('Venda')->prefix('#'),
                Tables\Columns\TextColumn::make('issued_at')->label('Emissão')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('total_amount')->label('Valor')->money('BRL'),
                Tables\Columns\TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state) => FiscalDocument::statusLabels()[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        FiscalDocument::STATUS_AUTHORIZED => 'success',
                        FiscalDocument::STATUS_CONTINGENCY => 'warning',
                        FiscalDocument::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('status_message')->label('Retorno da SEFAZ')->limit(60)->wrap()
                    ->tooltip(fn (FiscalDocument $r) => $r->status_message),
                Tables\Columns\TextColumn::make('environment')->label('Ambiente')
                    ->formatStateUsing(fn ($state) => (int) $state === 1 ? 'Produção' : 'Homologação')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('access_key')->label('Chave de acesso')->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Situação')->options(FiscalDocument::statusLabels()),
                Tables\Filters\Filter::make('month')
                    ->label('Mês atual')
                    ->query(fn (Builder $query) => $query->whereBetween('issued_at', [now()->startOfMonth(), now()->endOfMonth()])),
            ])
            ->recordActions([
                Action::make('danfce')
                    ->label('Cupom')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->visible(fn (FiscalDocument $r) => $r->isValidForCustomer() || $r->status === FiscalDocument::STATUS_CANCELLED)
                    ->url(fn (FiscalDocument $r) => route('admin.pos.danfce', ['company' => Filament::getTenant()->uuid, 'document' => $r->uuid]))
                    ->openUrlInNewTab(),
                Action::make('xml')
                    ->label('XML')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->visible(fn (FiscalDocument $r) => filled($r->xml) && $r->status !== FiscalDocument::STATUS_REJECTED)
                    ->action(fn (FiscalDocument $r) => response()->streamDownload(
                        fn () => print ($r->xml),
                        ($r->access_key ?: 'nfce-'.$r->number).'-nfce.xml',
                        ['Content-Type' => 'application/xml'],
                    )),
                Action::make('retry')
                    ->label('Reenviar')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (FiscalDocument $r) => in_array($r->status, [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_PENDING], true))
                    ->requiresConfirmation()
                    ->modalDescription('Rejeitada por cadastro (ex.: NCM)? Corrija o produto antes de reenviar.')
                    ->action(function (FiscalDocument $r) {
                        try {
                            $doc = app(NfceService::class)->retry($r);
                        } catch (ValidationException $e) {
                            Notification::make()->title(collect($e->errors())->flatten()->first())->danger()->send();

                            return;
                        }

                        $ok = $doc->status === FiscalDocument::STATUS_AUTHORIZED;
                        Notification::make()
                            ->title($ok ? 'NFC-e autorizada' : 'Ainda não autorizada')
                            ->body($ok ? null : $doc->status_message)
                            ->{$ok ? 'success' : 'warning'}()
                            ->send();
                    }),
                Action::make('cancel')
                    ->label('Cancelar NFC-e')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (FiscalDocument $r) => in_array($r->status, [FiscalDocument::STATUS_AUTHORIZED, FiscalDocument::STATUS_CONTINGENCY], true))
                    ->modalDescription('Para cancelar a venda inteira (estoque e caixa), use o cancelamento de venda no PDV (F9 → 4). Aqui cancela só a nota.')
                    ->schema([
                        Textarea::make('reason')->label('Justificativa')->required()->minLength(15)->maxLength(255)
                            ->helperText('Mínimo de 15 caracteres (exigência da SEFAZ).'),
                    ])
                    ->action(function (FiscalDocument $r, array $data) {
                        try {
                            app(NfceService::class)->cancel($r, $data['reason']);
                        } catch (ValidationException $e) {
                            Notification::make()->title('Não foi possível cancelar')->body(collect($e->errors())->flatten()->first())->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('NFC-e cancelada na SEFAZ')->success()->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFiscalDocuments::route('/'),
        ];
    }
}
