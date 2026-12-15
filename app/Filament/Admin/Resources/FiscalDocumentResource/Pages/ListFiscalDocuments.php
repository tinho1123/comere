<?php

namespace App\Filament\Admin\Resources\FiscalDocumentResource\Pages;

use App\Filament\Admin\Pages\NfceSettings;
use App\Filament\Admin\Resources\FiscalDocumentResource;
use App\Models\FiscalDocument;
use App\Services\Fiscal\NfceService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use ZipArchive;

class ListFiscalDocuments extends ListRecords
{
    protected static string $resource = FiscalDocumentResource::class;

    public function getSubheading(): string|HtmlString|null
    {
        $old = FiscalDocument::where('company_id', Filament::getTenant()->id)
            ->where('status', FiscalDocument::STATUS_CONTINGENCY)
            ->where('issued_at', '<', now()->subHours(20))
            ->count();

        if ($old) {
            return new HtmlString('<span style="color:#ef4444;font-weight:700">'.$old.' NFC-e em contingência há mais de 20 horas. '
                .'A SEFAZ exige a transmissão em até 24 horas: verifique a internet da loja e clique em "Transmitir pendentes".</span>');
        }

        return null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('transmit')
                ->label('Transmitir pendentes')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('warning')
                ->visible(fn () => FiscalDocument::where('company_id', Filament::getTenant()->id)
                    ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING])->exists())
                ->action(function () {
                    $n = app(NfceService::class)->transmitPending(Filament::getTenant());
                    Notification::make()->title($n ? "{$n} NFC-e autorizada(s)" : 'Nenhuma autorizada agora — SEFAZ ainda indisponível?')
                        ->{$n ? 'success' : 'warning'}()->send();
                }),
            Action::make('export')
                ->label('XMLs do mês (contador)')
                ->icon('heroicon-o-archive-box-arrow-down')
                ->color('gray')
                ->schema([
                    Select::make('month')->label('Mês')->required()->default(now()->format('Y-m'))
                        ->options(collect(range(0, 11))->mapWithKeys(fn ($i) => [
                            now()->startOfMonth()->subMonths($i)->format('Y-m') => ucfirst(now()->startOfMonth()->subMonths($i)->translatedFormat('F/Y')),
                        ])),
                ])
                ->action(fn (array $data) => $this->exportMonth($data['month'])),
            Action::make('settings')
                ->label('Configuração')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->url(fn () => NfceSettings::getUrl()),
        ];
    }

    public function exportMonth(string $month)
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        $docs = FiscalDocument::where('company_id', Filament::getTenant()->id)
            ->whereBetween('issued_at', [$start, $start->copy()->endOfMonth()])
            ->whereIn('status', [FiscalDocument::STATUS_AUTHORIZED, FiscalDocument::STATUS_CANCELLED])
            ->whereNotNull('xml')
            ->orderBy('number')
            ->get();

        if ($docs->isEmpty()) {
            Notification::make()->title('Nenhuma NFC-e autorizada neste mês.')->warning()->send();

            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'nfce');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($docs as $doc) {
            $zip->addFromString(($doc->access_key ?: $doc->number).'-nfce.xml', $doc->xml);
            if ($doc->cancel_xml) {
                $zip->addFromString('cancelamentos/'.($doc->access_key ?: $doc->number).'-canc.xml', $doc->cancel_xml);
            }
        }

        $zip->close();

        return response()->download($path, 'nfce-'.$month.'.zip')->deleteFileAfterSend();
    }
}
