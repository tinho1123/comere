<?php

namespace App\Services\Fiscal;

use App\Filament\Admin\Resources\FiscalDocumentResource;
use App\Models\Company;
use App\Models\FiscalDocument;
use App\Services\PushNotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Avisa a loja das NFC-e que precisam de alguém.
 *
 * Uma nota em contingência (ou na fila) é transmitida sozinha a cada 5 minutos;
 * se passar de 1 hora sem sair, algo está errado (certificado, cadastro, SEFAZ).
 * A SEFAZ exige a transmissão em até 24 horas da emissão. Nota rejeitada quer
 * dizer venda sem documento fiscal válido até alguém corrigir.
 *
 * Estágios (fiscal_documents.alert_stage), para cada aviso sair uma vez só:
 * 1 atenção (parada há 1 h ou rejeitada) · 2 faltam 4 h para o prazo · 3 prazo vencido.
 */
class FiscalAlerts
{
    public const ATTENTION = 1;

    public const NEAR_DEADLINE = 2;

    public const OVERDUE = 3;

    public const DEADLINE_HOURS = 24;

    private const STUCK_AFTER_HOURS = 1;

    private const NEAR_DEADLINE_HOURS = 20;

    /** Estágio que a nota merece agora (0 = nada a avisar). */
    public function stageOf(FiscalDocument $doc, ?Carbon $now = null): int
    {
        $now ??= now();

        if ($doc->status === FiscalDocument::STATUS_REJECTED) {
            return self::ATTENTION;
        }

        if (! in_array($doc->status, [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING], true)) {
            return 0;
        }

        $hours = $this->issuedAt($doc)->diffInMinutes($now) / 60;

        return match (true) {
            $hours >= self::DEADLINE_HOURS => self::OVERDUE,
            $hours >= self::NEAR_DEADLINE_HOURS => self::NEAR_DEADLINE,
            $hours >= self::STUCK_AFTER_HOURS => self::ATTENTION,
            default => 0,
        };
    }

    /**
     * Notas da loja que precisam de atenção agora.
     *
     * @return Collection<int, FiscalDocument>
     */
    public function problems(Company $company): Collection
    {
        return FiscalDocument::where('company_id', $company->id)
            ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING, FiscalDocument::STATUS_REJECTED])
            ->orderBy('id')
            ->get()
            ->filter(fn (FiscalDocument $doc) => $this->stageOf($doc) > 0)
            ->values();
    }

    /**
     * Resumo para a faixa do painel, ou null se está tudo em ordem.
     *
     * @return array{stage: int, title: string, detail: string}|null
     */
    public function summary(Company $company): ?array
    {
        $problems = $this->problems($company);

        if ($problems->isEmpty()) {
            return null;
        }

        $stage = $problems->max(fn ($doc) => $this->stageOf($doc));
        $rejected = $problems->where('status', FiscalDocument::STATUS_REJECTED)->count();
        $waiting = $problems->count() - $rejected;
        $oldest = $problems->where('status', '!=', FiscalDocument::STATUS_REJECTED)
            ->map(fn ($doc) => $this->issuedAt($doc))->min();

        $parts = [];
        if ($waiting) {
            $hours = (int) floor($oldest->diffInMinutes(now()) / 60);
            $parts[] = $waiting.' sem transmitir à SEFAZ (a mais antiga há '.$hours.' h)';
        }
        if ($rejected) {
            $parts[] = $rejected.' '.($rejected === 1 ? 'rejeitada' : 'rejeitadas');
        }

        $count = $problems->count();
        $title = $count.' '.($count === 1 ? 'NFC-e precisa' : 'NFC-e precisam').' de atenção: '.implode(' e ', $parts).'.';

        $detail = match ($stage) {
            self::OVERDUE => 'Passou o prazo de 24 h da SEFAZ para transmitir a nota em contingência. Abra a nota, veja o retorno da SEFAZ e fale com o contador.',
            self::NEAR_DEADLINE => 'A SEFAZ exige a transmissão em até 24 h da venda. Faltam menos de 4 h: abra a nota e veja o retorno da SEFAZ.',
            default => $rejected && ! $waiting
                ? 'Venda sem documento fiscal válido até a nota ser corrigida. Abra a nota e veja o motivo.'
                : 'O sistema tenta transmitir a cada 5 minutos e não conseguiu. Confira a internet, o certificado e o retorno da SEFAZ na nota.',
        };

        return ['stage' => $stage, 'title' => $title, 'detail' => $detail];
    }

    /**
     * Rotina: manda um push para cada loja que tem nota subindo de estágio.
     *
     * @return int lojas avisadas
     */
    public function notifyAll(): int
    {
        $notified = 0;

        FiscalDocument::query()
            ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING, FiscalDocument::STATUS_REJECTED])
            ->where('alert_stage', '<', self::OVERDUE)
            ->get()
            ->groupBy('company_id')
            ->each(function (Collection $docs, int $companyId) use (&$notified) {
                $rising = $docs->filter(fn (FiscalDocument $doc) => $this->stageOf($doc) > $doc->alert_stage);

                if ($rising->isEmpty()) {
                    return;
                }

                $company = Company::find($companyId);
                $summary = $company ? $this->summary($company) : null;

                if ($summary) {
                    try {
                        // Só aqui: o serviço de push é pesado e a faixa do painel não precisa dele.
                        app(PushNotificationService::class)->notifyCompany($companyId, 'Nota fiscal precisa de atenção', $summary['title'],
                            FiscalDocumentResource::getUrl('index', tenant: $company), ['tag' => 'fiscal-alert']);
                        $notified++;
                    } catch (Throwable $e) {
                        Log::warning('Alerta fiscal: falha no push', ['company_id' => $companyId, 'error' => $e->getMessage()]);
                    }

                    Log::warning('Alerta fiscal: '.$summary['title'], ['company_id' => $companyId, 'stage' => $summary['stage']]);
                }

                $rising->each(fn (FiscalDocument $doc) => $doc->forceFill(['alert_stage' => $this->stageOf($doc)])->saveQuietly());
            });

        return $notified;
    }

    private function issuedAt(FiscalDocument $doc): Carbon
    {
        return Carbon::parse($doc->issued_at ?? $doc->created_at);
    }
}
