<?php

namespace App\Services\Fiscal;

use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\IncomingNfe;
use App\Models\PurchaseInvoice;
use App\Models\User;
use App\Services\Stock\PurchaseInvoiceService;
use DOMDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use NFePHP\NFe\Tools;
use Throwable;

/**
 * Busca na SEFAZ (Distribuição DF-e, Ambiente Nacional) as NF-e de compra
 * emitidas contra o CNPJ da loja, a partir da chave lida no código de
 * barras do DANFE ou da sincronização periódica.
 *
 * O XML completo só é liberado depois da "Ciência da Operação" (evento
 * 210210), que este serviço registra sozinho. A liberação costuma levar
 * alguns minutos; até lá a nota fica "Aguardando SEFAZ" e é buscada de novo
 * pelo agendador. O envio do arquivo XML continua como alternativa.
 */
class IncomingNfeService
{
    /** Notas de compra são sempre reais: a consulta é feita em produção. */
    private const ENVIRONMENT = CompanyFiscalSetting::ENV_PRODUCTION;

    private const EVENT_CIENCIA = 210210;

    /** Depois disso sem a SEFAZ liberar, desiste e sugere o XML. */
    private const GIVE_UP_AFTER_HOURS = 48;

    public function __construct(
        private NfceService $nfce,
        private PurchaseInvoiceService $invoices,
    ) {}

    // ------------------------------------------------------------------
    // Chave de acesso
    // ------------------------------------------------------------------

    public static function normalizeKey(string $raw): string
    {
        return preg_replace('/\D/', '', $raw);
    }

    public static function validKey(string $key): bool
    {
        if (! preg_match('/^\d{44}$/', $key)) {
            return false;
        }

        $sum = 0;
        $weight = 2;
        for ($i = 42; $i >= 0; $i--) {
            $sum += (int) $key[$i] * $weight;
            $weight = $weight === 9 ? 2 : $weight + 1;
        }

        $dv = 11 - ($sum % 11);

        return (int) $key[43] === ($dv >= 10 ? 0 : $dv);
    }

    /** @return array{issuer_document: string, model: string, series: int, number: int} */
    public static function keyParts(string $key): array
    {
        return [
            'issuer_document' => substr($key, 6, 14),
            'model' => substr($key, 20, 2),
            'series' => (int) substr($key, 22, 3),
            'number' => (int) substr($key, 25, 9),
        ];
    }

    // ------------------------------------------------------------------
    // Pela chave do DANFE
    // ------------------------------------------------------------------

    /**
     * Pede a nota pela chave. Devolve a nota de entrada (rascunho) quando o
     * XML já veio; senão a IncomingNfe aguardando a SEFAZ.
     *
     * @return array{invoice: ?PurchaseInvoice, incoming: ?IncomingNfe, message: string}
     */
    public function requestByKey(Company $company, ?User $user, string $raw): array
    {
        $key = self::normalizeKey($raw);

        if (strlen($key) !== 44) {
            $this->fail('O código lido não é a chave de acesso (44 números) do DANFE. Bipe o código de barras da nota ou digite a chave.');
        }

        if (! self::validKey($key)) {
            $this->fail('Chave de acesso inválida (o dígito final não confere). Bipe de novo ou confira a digitação.');
        }

        $parts = self::keyParts($key);

        if ($parts['model'] === '65') {
            $this->fail('Esta é uma NFC-e (cupom de consumidor), não uma nota de compra.');
        }

        if ($parts['model'] !== '55') {
            $this->fail('Esta chave não é de uma NF-e (modelo 55).');
        }

        $existing = PurchaseInvoice::where('company_id', $company->id)->where('access_key', $key)->first();

        if ($existing?->isConfirmed()) {
            $this->fail("A nota {$existing->number} já deu entrada no estoque em {$existing->confirmed_at->format('d/m/Y H:i')}.");
        }

        if ($existing) {
            return ['invoice' => $existing, 'incoming' => null, 'message' => 'Esta nota já foi importada. Continue a conferência.'];
        }

        $settings = CompanyFiscalSetting::where('company_id', $company->id)->first();

        if (! $settings?->canUseDfe()) {
            $this->fail('Para buscar a nota na SEFAZ, cadastre o certificado digital A1 em Configurações → Nota Fiscal (NFC-e). Enquanto isso, envie o XML do fornecedor.');
        }

        $incoming = IncomingNfe::firstOrCreate(
            ['company_id' => $company->id, 'access_key' => $key],
            [
                'user_id' => $user?->id,
                'source' => IncomingNfe::SOURCE_BARCODE,
                'status' => IncomingNfe::STATUS_PENDING,
                'issuer_document' => $parts['issuer_document'],
                'number' => $parts['number'],
                'series' => $parts['series'],
            ],
        );

        if ($incoming->status === IncomingNfe::STATUS_CANCELLED) {
            $this->fail('A SEFAZ informa que esta nota foi cancelada pelo fornecedor. Não dê entrada nela.');
        }

        // Quem bipou a nota é quem vai conferir.
        $incoming->fill([
            'user_id' => $incoming->user_id ?? $user?->id,
            'status' => $incoming->status === IncomingNfe::STATUS_AVAILABLE ? IncomingNfe::STATUS_AVAILABLE : IncomingNfe::STATUS_PENDING,
        ])->save();

        $incoming = $this->fetch($incoming, $settings);

        return [
            'invoice' => $incoming->purchaseInvoice,
            'incoming' => $incoming,
            'message' => $incoming->message ?? '',
        ];
    }

    /**
     * Consulta a SEFAZ pela chave e anda o que der: importa se o XML veio,
     * registra a ciência se falta, agenda nova tentativa se não liberou.
     */
    public function fetch(IncomingNfe $incoming, ?CompanyFiscalSetting $settings = null): IncomingNfe
    {
        $settings ??= CompanyFiscalSetting::where('company_id', $incoming->company_id)->first();

        if (! $settings?->canUseDfe()) {
            return $this->later($incoming, 60, 'Certificado digital ausente ou vencido.');
        }

        if ($incoming->status === IncomingNfe::STATUS_AVAILABLE && $incoming->xml) {
            return $this->import($incoming);
        }

        $incoming->increment('attempts');

        try {
            $tools = $this->tools($settings);
            [$cStat, $motivo, $docs] = $this->parseDistribution($tools->sefazDistDFe(0, 0, $incoming->access_key));
        } catch (Throwable $e) {
            Log::warning('DF-e: falha ao consultar chave', ['company_id' => $incoming->company_id, 'key' => $incoming->access_key, 'error' => $e->getMessage()]);

            return $this->later($incoming, 5, 'Sem comunicação com a SEFAZ. Uma nova tentativa é feita sozinha em alguns minutos.');
        }

        switch ($cStat) {
            case '138':
                $this->applyDocuments($incoming->company_id, $docs);
                $incoming->refresh();

                if ($incoming->status === IncomingNfe::STATUS_CANCELLED) {
                    return $incoming;
                }

                if ($incoming->status === IncomingNfe::STATUS_AVAILABLE) {
                    return $this->import($incoming);
                }

                return $this->requestCiencia($incoming, $tools);

            case '137': // ainda não chegou ao Ambiente Nacional
            case '633': // falta a manifestação do destinatário
                return $this->requestCiencia($incoming, $tools);

            case '632':
                return $this->unavailable($incoming, 'A SEFAZ só libera o download de notas recentes e esta passou do prazo. Use o XML enviado pelo fornecedor.');

            case '640':
            case '641':
                return $this->unavailable($incoming, 'A SEFAZ informa que esta nota não foi emitida para o CNPJ da loja. Confira se a nota é desta loja.');

            case '656':
                return $this->later($incoming, 60, 'A SEFAZ pediu para aguardar antes de novas consultas. Nova tentativa em 1 hora.');

            default:
                return $this->later($incoming, 10, trim("SEFAZ: {$cStat} {$motivo}"));
        }
    }

    /**
     * Tenta de novo as notas aguardando liberação (rodar pelo agendador).
     */
    public function retryPending(?Company $company = null): int
    {
        $done = 0;

        IncomingNfe::query()
            ->where('status', IncomingNfe::STATUS_PENDING)
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->when($company, fn ($q) => $q->where('company_id', $company->id))
            ->orderBy('id')
            ->limit(50)
            ->get()
            ->each(function (IncomingNfe $incoming) use (&$done) {
                if ($incoming->created_at->lt(now()->subHours(self::GIVE_UP_AFTER_HOURS))) {
                    $this->unavailable($incoming, 'A SEFAZ não liberou o XML desta nota. Peça o arquivo XML ao fornecedor e use "Enviar XML".');

                    return;
                }

                if ($this->fetch($incoming)->status === IncomingNfe::STATUS_IMPORTED) {
                    $done++;
                }
            });

        return $done;
    }

    // ------------------------------------------------------------------
    // Sincronização: notas emitidas contra o CNPJ (sem precisar do papel)
    // ------------------------------------------------------------------

    /**
     * Busca as novidades desde o último NSU. A SEFAZ exige esperar 1 hora
     * quando não há nada novo; respeitamos isso para não ser bloqueado.
     *
     * @return array{found: int, message: string}
     */
    public function sync(Company $company, bool $force = false): array
    {
        $settings = CompanyFiscalSetting::where('company_id', $company->id)->first();

        if (! $settings?->canUseDfe()) {
            return ['found' => 0, 'message' => 'Cadastre o certificado digital A1 para buscar as notas na SEFAZ.'];
        }

        if ($settings->dfe_next_sync_at?->isFuture()) {
            return ['found' => 0, 'message' => 'A SEFAZ só permite nova busca a partir das '.$settings->dfe_next_sync_at->format('H:i').'.'];
        }

        $before = IncomingNfe::where('company_id', $company->id)->count();
        $message = 'Busca concluída.';

        try {
            $tools = $this->tools($settings);

            for ($round = 0; $round < 20; $round++) {
                $response = $tools->sefazDistDFe((int) $settings->dfe_last_nsu);
                [$cStat, $motivo, $docs, $ultNSU, $maxNSU] = $this->parseDistribution($response);

                if ($cStat === '138') {
                    $this->applyDocuments($company->id, $docs, IncomingNfe::SOURCE_SYNC);
                    $settings->dfe_last_nsu = max((int) $settings->dfe_last_nsu, $ultNSU);

                    if ($ultNSU >= $maxNSU) {
                        $settings->dfe_next_sync_at = now()->addHour();
                        break;
                    }

                    continue;
                }

                // 137 = nada novo; 656 = consultou cedo demais. Os dois pedem 1 hora.
                if ($ultNSU) {
                    $settings->dfe_last_nsu = max((int) $settings->dfe_last_nsu, $ultNSU);
                }
                $settings->dfe_next_sync_at = now()->addHour();
                $message = $cStat === '137' ? 'Nenhuma nota nova na SEFAZ.' : trim("SEFAZ: {$cStat} {$motivo}");
                break;
            }
        } catch (Throwable $e) {
            Log::warning('DF-e: falha na sincronização', ['company_id' => $company->id, 'error' => $e->getMessage()]);
            $settings->dfe_next_sync_at = now()->addMinutes(15);
            $message = 'Sem comunicação com a SEFAZ. Tentaremos de novo mais tarde.';
        }

        $settings->save();

        // Notas pedidas pelo DANFE cujo XML chegou pela sincronização.
        IncomingNfe::where('company_id', $company->id)
            ->where('source', IncomingNfe::SOURCE_BARCODE)
            ->where('status', IncomingNfe::STATUS_AVAILABLE)
            ->get()
            ->each(fn (IncomingNfe $n) => $this->import($n));

        $found = IncomingNfe::where('company_id', $company->id)->count() - $before;

        return ['found' => $found, 'message' => $found ? "{$found} nota(s) nova(s) encontrada(s)." : $message];
    }

    /** Sincroniza as lojas com certificado cuja hora chegou (agendador). */
    public function syncDue(): void
    {
        CompanyFiscalSetting::query()
            ->whereNotNull('certificate')
            ->where(fn ($q) => $q->whereNull('dfe_next_sync_at')->orWhere('dfe_next_sync_at', '<=', now()))
            ->with('company')
            ->get()
            ->filter(fn (CompanyFiscalSetting $s) => $s->company && $s->canUseDfe())
            ->each(fn (CompanyFiscalSetting $s) => $this->sync($s->company));
    }

    // ------------------------------------------------------------------
    // Internos
    // ------------------------------------------------------------------

    private function requestCiencia(IncomingNfe $incoming, Tools $tools): IncomingNfe
    {
        if (! $incoming->manifested_at) {
            try {
                $dom = $this->load($tools->sefazManifesta($incoming->access_key, self::EVENT_CIENCIA));
                $cStat = $this->firstValue($dom, 'retEvento', 'cStat') ?? $this->firstValue($dom, 'retEnvEvento', 'cStat');
                $motivo = $this->firstValue($dom, 'retEvento', 'xMotivo') ?? '';

                if (in_array($cStat, ['135', '136', '573'], true)) { // 573 = ciência já registrada
                    $incoming->manifested_at = now();
                } elseif ($cStat === '650') {
                    $incoming->update(['status' => IncomingNfe::STATUS_CANCELLED, 'message' => 'Nota cancelada pelo fornecedor.']);

                    return $incoming;
                } else {
                    return $this->later($incoming, 10, trim("SEFAZ recusou a ciência da operação: {$cStat} {$motivo}"));
                }
            } catch (Throwable $e) {
                Log::warning('DF-e: falha na ciência da operação', ['company_id' => $incoming->company_id, 'key' => $incoming->access_key, 'error' => $e->getMessage()]);

                return $this->later($incoming, 5, 'Sem comunicação com a SEFAZ. Uma nova tentativa é feita sozinha em alguns minutos.');
            }
        }

        $incoming->status = IncomingNfe::STATUS_PENDING;

        return $this->later($incoming, 3, 'Nota pedida à SEFAZ. O XML costuma ser liberado em alguns minutos e a nota aparece pronta para conferir.');
    }

    private function import(IncomingNfe $incoming): IncomingNfe
    {
        $user = $incoming->user ?? $incoming->company->users()->first();

        try {
            $invoice = $this->invoices->import($incoming->company, $user, (string) $incoming->xml);
        } catch (ValidationException $e) {
            $existing = PurchaseInvoice::where('company_id', $incoming->company_id)->where('access_key', $incoming->access_key)->first();

            if ($existing) {
                $invoice = $existing;
            } else {
                $incoming->update(['status' => IncomingNfe::STATUS_UNAVAILABLE, 'message' => collect($e->errors())->flatten()->first()]);

                return $incoming;
            }
        }

        $incoming->update([
            'status' => IncomingNfe::STATUS_IMPORTED,
            'purchase_invoice_id' => $invoice->id,
            'message' => 'Importada para conferência.',
            'next_attempt_at' => null,
        ]);

        return $incoming->load('purchaseInvoice');
    }

    /**
     * @param  array<int, array{nsu: int, schema: string, xml: string}>  $docs
     */
    private function applyDocuments(int $companyId, array $docs, string $source = IncomingNfe::SOURCE_BARCODE): void
    {
        foreach ($docs as $doc) {
            $dom = $this->load($doc['xml']);

            if (str_starts_with($doc['schema'], 'procNFe') || str_starts_with($doc['schema'], 'nfeProc')) {
                $key = $this->accessKeyOf($dom);
                if (! $key) {
                    continue;
                }

                $incoming = $this->upsert($companyId, $key, $source, $doc['nsu']);
                $incoming->fill([
                    'xml' => $doc['xml'],
                    'issuer_name' => $incoming->issuer_name ?? mb_substr((string) $this->firstValue($dom, 'emit', 'xNome'), 0, 255),
                    'issued_at' => $incoming->issued_at ?? $this->date($this->firstValue($dom, 'ide', 'dhEmi')),
                    'total_amount' => $incoming->total_amount ?? $this->firstValue($dom, 'ICMSTot', 'vNF'),
                ]);

                if (! in_array($incoming->status, [IncomingNfe::STATUS_IMPORTED, IncomingNfe::STATUS_CANCELLED], true)) {
                    $incoming->status = IncomingNfe::STATUS_AVAILABLE;
                }

                $incoming->save();

                continue;
            }

            if (str_starts_with($doc['schema'], 'resNFe')) {
                $key = $this->firstValue($dom, 'resNFe', 'chNFe');
                if (! $key) {
                    continue;
                }

                $incoming = $this->upsert($companyId, $key, $source, $doc['nsu']);
                $incoming->fill([
                    'issuer_document' => $this->firstValue($dom, 'resNFe', 'CNPJ') ?? $incoming->issuer_document,
                    'issuer_name' => mb_substr((string) $this->firstValue($dom, 'resNFe', 'xNome'), 0, 255) ?: $incoming->issuer_name,
                    'issued_at' => $this->date($this->firstValue($dom, 'resNFe', 'dhEmi')) ?? $incoming->issued_at,
                    'total_amount' => $this->firstValue($dom, 'resNFe', 'vNF') ?? $incoming->total_amount,
                ]);

                if ($this->firstValue($dom, 'resNFe', 'cSitNFe') === '3' && $incoming->status !== IncomingNfe::STATUS_IMPORTED) {
                    $incoming->status = IncomingNfe::STATUS_CANCELLED;
                    $incoming->message = 'Nota cancelada pelo fornecedor.';
                }

                $incoming->save();

                continue;
            }

            // Evento de cancelamento da nota pelo emitente.
            if (str_starts_with($doc['schema'], 'resEvento') || str_starts_with($doc['schema'], 'procEventoNFe')) {
                $tpEvento = $this->firstValue($dom, null, 'tpEvento');
                $key = $this->firstValue($dom, null, 'chNFe');

                if ($tpEvento === '110111' && $key) {
                    IncomingNfe::where('company_id', $companyId)->where('access_key', $key)
                        ->where('status', '!=', IncomingNfe::STATUS_IMPORTED)
                        ->update(['status' => IncomingNfe::STATUS_CANCELLED, 'message' => 'Nota cancelada pelo fornecedor.']);
                }
            }
        }
    }

    private function upsert(int $companyId, string $key, string $source, ?int $nsu): IncomingNfe
    {
        $parts = self::keyParts($key);

        $incoming = IncomingNfe::firstOrNew(['company_id' => $companyId, 'access_key' => $key]);

        if (! $incoming->exists) {
            $incoming->fill([
                'source' => $source,
                'status' => IncomingNfe::STATUS_SUMMARY,
                'issuer_document' => $parts['issuer_document'],
                'number' => $parts['number'],
                'series' => $parts['series'],
            ]);
        }

        $incoming->nsu ??= $nsu;

        return $incoming;
    }

    private function later(IncomingNfe $incoming, int $minutes, string $message): IncomingNfe
    {
        $incoming->fill(['next_attempt_at' => now()->addMinutes($minutes), 'message' => mb_substr($message, 0, 255)]);

        if ($incoming->status !== IncomingNfe::STATUS_SUMMARY) {
            $incoming->status = IncomingNfe::STATUS_PENDING;
        }

        $incoming->save();

        return $incoming;
    }

    private function unavailable(IncomingNfe $incoming, string $message): IncomingNfe
    {
        $incoming->update(['status' => IncomingNfe::STATUS_UNAVAILABLE, 'message' => $message, 'next_attempt_at' => null]);

        return $incoming;
    }

    private function tools(CompanyFiscalSetting $settings): Tools
    {
        return $this->nfce->tools($settings, 55, self::ENVIRONMENT);
    }

    /**
     * @return array{0: string, 1: string, 2: array<int, array{nsu: int, schema: string, xml: string}>, 3: int, 4: int}
     */
    private function parseDistribution(string $response): array
    {
        $dom = $this->load($response);
        $docs = [];

        foreach ($dom->getElementsByTagName('docZip') as $node) {
            $xml = @gzdecode((string) base64_decode($node->nodeValue, true));

            if ($xml === false || $xml === '') {
                continue;
            }

            $docs[] = [
                'nsu' => (int) $node->getAttribute('NSU'),
                'schema' => (string) $node->getAttribute('schema'),
                'xml' => $xml,
            ];
        }

        return [
            (string) $this->firstValue($dom, 'retDistDFeInt', 'cStat'),
            (string) $this->firstValue($dom, 'retDistDFeInt', 'xMotivo'),
            $docs,
            (int) $this->firstValue($dom, 'retDistDFeInt', 'ultNSU'),
            (int) $this->firstValue($dom, 'retDistDFeInt', 'maxNSU'),
        ];
    }

    private function load(string $xml): DOMDocument
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $ok) {
            throw new \RuntimeException('Resposta da SEFAZ em formato inesperado.');
        }

        return $dom;
    }

    /** Primeiro valor de <$tag>, opcionalmente dentro de <$parent>. */
    private function firstValue(DOMDocument $dom, ?string $parent, string $tag): ?string
    {
        $scope = $parent ? $dom->getElementsByTagName($parent)->item(0) : $dom;

        if (! $scope) {
            return null;
        }

        $node = $scope->getElementsByTagName($tag)->item(0);

        return $node ? trim($node->nodeValue) : null;
    }

    private function accessKeyOf(DOMDocument $dom): ?string
    {
        $inf = $dom->getElementsByTagName('infNFe')->item(0);

        if ($inf && preg_match('/(\d{44})/', $inf->getAttribute('Id'), $m)) {
            return $m[1];
        }

        return $this->firstValue($dom, 'infProt', 'chNFe');
    }

    private function date(?string $value): ?Carbon
    {
        return $value ? Carbon::parse($value)->setTimezone(config('app.timezone')) : null;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['access_key' => $message]);
    }
}
