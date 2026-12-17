<?php

namespace App\Filament\Admin\Resources;

use App\Filament\Admin\Resources\IncomingNfeResource\Pages;
use App\Filament\Concerns\RequiresPermission;
use App\Models\CompanyFiscalSetting;
use App\Models\IncomingNfe;
use App\Services\Fiscal\IncomingNfeService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Notas de compra emitidas contra o CNPJ da loja, vindas da SEFAZ: as
 * pedidas pelo código de barras do DANFE e as achadas na sincronização.
 */
class IncomingNfeResource extends Resource
{
    use RequiresPermission;

    protected static ?string $model = IncomingNfe::class;

    protected static ?string $slug = 'notas-a-receber';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?string $navigationLabel = 'Notas a receber';

    protected static ?string $modelLabel = 'Nota a receber';

    protected static ?string $pluralModelLabel = 'Notas a receber';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 4;

    public static function getNavigationGroup(): ?string
    {
        return 'Estoque';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = IncomingNfe::where('company_id', Filament::getTenant()?->id)
            ->whereIn('status', [IncomingNfe::STATUS_SUMMARY, IncomingNfe::STATUS_AVAILABLE])
            ->count();

        return $count ? (string) $count : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('company_id', Filament::getTenant()->id);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Nenhuma nota ainda')
            ->emptyStateDescription('As notas emitidas para o CNPJ da loja aparecem aqui sozinhas, buscadas na SEFAZ de hora em hora. Também dá para bipar o DANFE em "Entrada de notas".')
            ->columns([
                Tables\Columns\TextColumn::make('issuer_name')->label('Fornecedor')->searchable()->wrap()
                    ->default('—')
                    ->description(fn (IncomingNfe $r) => $r->issuer_document ? CompanyFiscalSetting::formatCnpj($r->issuer_document) : null),
                Tables\Columns\TextColumn::make('number')->label('NF-e')
                    ->formatStateUsing(fn ($state, IncomingNfe $r) => $state.($r->series ? ' · série '.$r->series : '')),
                Tables\Columns\TextColumn::make('issued_at')->label('Emissão')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('total_amount')->label('Valor')->money('BRL'),
                Tables\Columns\TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state) => IncomingNfe::statusLabels()[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        IncomingNfe::STATUS_AVAILABLE, IncomingNfe::STATUS_SUMMARY => 'info',
                        IncomingNfe::STATUS_PENDING => 'warning',
                        IncomingNfe::STATUS_IMPORTED => 'success',
                        default => 'danger',
                    }),
                Tables\Columns\TextColumn::make('message')->label('Observação')->wrap()->limit(80)->toggleable(),
                Tables\Columns\TextColumn::make('access_key')->label('Chave')->copyable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label('Situação')->options(IncomingNfe::statusLabels()),
            ])
            ->recordActions([
                Action::make('open')
                    ->label('Conferir')
                    ->icon('heroicon-o-clipboard-document-check')
                    ->visible(fn (IncomingNfe $r) => $r->purchase_invoice_id !== null)
                    ->url(fn (IncomingNfe $r) => PurchaseInvoiceResource::getUrl('edit', ['record' => $r->purchaseInvoice])),
                Action::make('fetch')
                    ->label(fn (IncomingNfe $r) => $r->status === IncomingNfe::STATUS_PENDING ? 'Buscar de novo' : 'Importar')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (IncomingNfe $r) => $r->canImport())
                    ->action(function (IncomingNfe $r, $livewire) {
                        if ($r->status === IncomingNfe::STATUS_SUMMARY) {
                            $r->update(['status' => IncomingNfe::STATUS_PENDING, 'user_id' => auth()->id()]);
                        }

                        $r = app(IncomingNfeService::class)->fetch($r);

                        if ($r->status === IncomingNfe::STATUS_IMPORTED) {
                            Notification::make()->title("NF-e {$r->number} pronta para conferir")->success()->send();
                            $livewire->redirect(PurchaseInvoiceResource::getUrl('edit', ['record' => $r->purchaseInvoice]));

                            return;
                        }

                        Notification::make()
                            ->title($r->status === IncomingNfe::STATUS_PENDING ? 'Aguardando a SEFAZ' : 'Nota indisponível')
                            ->body($r->message)
                            ->{$r->status === IncomingNfe::STATUS_PENDING ? 'info' : 'danger'}()
                            ->send();
                    }),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIncomingNfes::route('/'),
        ];
    }
}
