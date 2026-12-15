<?php

namespace App\Services\Fiscal;

use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapInterface;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Tools;
use Throwable;

/**
 * Emissão da NFC-e (modelo 65) das vendas do PDV.
 *
 * - issue(): reserva o número, monta, assina e transmite. Sem resposta da
 *   SEFAZ (internet ou SEFAZ fora), emite em contingência offline: a nota
 *   vale para o cliente e é transmitida depois por transmitPending().
 * - cancel(): cancela na SEFAZ dentro do prazo do estado (RJ: 30 minutos).
 */
class NfceService
{
    /** cStat de "lote processado"/"autorizado o uso". */
    private const AUTHORIZED = ['100', '150'];

    /** Rejeição de duplicidade: a nota já está na SEFAZ (ex.: resposta perdida). */
    private const DUPLICATED = ['204', '539'];

    public function __construct(private NfceXmlBuilder $builder) {}

    public function settingsFor(Company $company): ?CompanyFiscalSetting
    {
        return CompanyFiscalSetting::where('company_id', $company->id)->first();
    }

    public function isActive(Company $company): bool
    {
        return (bool) $this->settingsFor($company)?->canIssue();
    }

    /**
     * Produtos da venda que não podem sair na NFC-e (sem NCM válido).
     *
     * @param  iterable<Product>  $products
     * @return array<int, string>
     */
    public function productsMissingFiscalData(iterable $products): array
    {
        $missing = [];

        foreach ($products as $product) {
            if (! preg_match('/^\d{8}$/', (string) $product->ncm)) {
                $missing[] = $product->name;
            }
        }

        return $missing;
    }

    // ------------------------------------------------------------------
    // Emissão
    // ------------------------------------------------------------------

    /**
     * @param  string|null  $cpf  CPF do consumidor ("CPF na nota"), só números
     */
    public function issue(Order $order, ?string $cpf = null): FiscalDocument
    {
        $settings = $this->settingsFor($order->company);

        if (! $settings?->canIssue()) {
            throw ValidationException::withMessages(['nfce' => 'A NFC-e não está configurada ou ativada para esta loja.']);
        }

        $existing = FiscalDocument::where('company_id', $order->company_id)->where('order_id', $order->id)
            ->whereIn('status', [FiscalDocument::STATUS_AUTHORIZED, FiscalDocument::STATUS_CONTINGENCY])->first();

        if ($existing) {
            return $existing;
        }

        $doc = $this->reserveNumber($settings, $order);

        return $this->transmit($doc, $settings, $order, $cpf);
    }

    /**
     * Nova tentativa para uma nota rejeitada (depois de corrigir o cadastro)
     * ou em contingência. Mantém o número: rejeição não consome numeração.
     */
    public function retry(FiscalDocument $doc): FiscalDocument
    {
        if (! in_array($doc->status, [FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING], true)) {
            return $doc;
        }

        $settings = $this->settingsFor($doc->company);

        if (! $settings?->isReady()) {
            throw ValidationException::withMessages(['nfce' => 'Configuração fiscal incompleta.']);
        }

        if ($doc->status === FiscalDocument::STATUS_CONTINGENCY && $doc->xml) {
            return $this->sendSigned($doc, $settings, $doc->xml);
        }

        // Reenvio (ex.: depois de corrigir o NCM): mantém o CPF da nota original.
        $cpf = preg_match('/<dest>.*?<CPF>(\d{11})<\/CPF>/s', (string) $doc->xml, $m) ? $m[1] : null;

        return $this->transmit($doc, $settings, $doc->order, $cpf);
    }

    /**
     * Transmite as notas emitidas em contingência (rodar a cada poucos
     * minutos pelo agendador). Devolve quantas foram autorizadas.
     */
    public function transmitPending(?Company $company = null, int $limit = 100): int
    {
        $authorized = 0;

        FiscalDocument::query()
            ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING])
            ->when($company, fn ($q) => $q->where('company_id', $company->id))
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (FiscalDocument $doc) use (&$authorized) {
                try {
                    if ($this->retry($doc)->status === FiscalDocument::STATUS_AUTHORIZED) {
                        $authorized++;
                    }
                } catch (Throwable $e) {
                    Log::warning('NFC-e: falha ao transmitir pendente', ['document' => $doc->id, 'company_id' => $doc->company_id, 'error' => $e->getMessage()]);
                }
            });

        return $authorized;
    }

    private function reserveNumber(CompanyFiscalSetting $settings, Order $order): FiscalDocument
    {
        return DB::transaction(function () use ($settings, $order) {
            $locked = CompanyFiscalSetting::whereKey($settings->id)->lockForUpdate()->first();
            $number = max(1, (int) $locked->nfce_next_number);

            // Pula números que já existem (ex.: série reaproveitada).
            while (FiscalDocument::where('company_id', $order->company_id)->where('model', '65')
                ->where('environment', $locked->environment)->where('series', $locked->nfce_series)
                ->where('number', $number)->exists()) {
                $number++;
            }

            $locked->update(['nfce_next_number' => $number + 1]);

            return FiscalDocument::create([
                'company_id' => $order->company_id,
                'order_id' => $order->id,
                'model' => '65',
                'environment' => $locked->environment,
                'series' => $locked->nfce_series,
                'number' => $number,
                'status' => FiscalDocument::STATUS_PENDING,
                'total_amount' => $order->total_amount,
            ]);
        });
    }

    private function transmit(FiscalDocument $doc, CompanyFiscalSetting $settings, Order $order, ?string $cpf): FiscalDocument
    {
        $issuedAt = now();
        $payments = $this->paymentsOf($order);

        try {
            $tools = $this->tools($settings);
            $xml = $this->builder->build($settings, $order, $payments, $doc->series, $doc->number, $issuedAt, false, $cpf);
            $signed = $tools->signNFe($xml);
        } catch (Throwable $e) {
            // Erro de montagem/validação: não adianta reenviar sem corrigir o cadastro.
            return $this->reject($doc, 'LOCAL', $this->friendlyBuildError($e));
        }

        $doc->update([
            'xml' => $signed,
            'access_key' => $this->keyOf($signed),
            'issued_at' => $issuedAt,
            'contingency' => false,
        ]);

        try {
            return $this->sendSigned($doc, $settings, $signed, $tools);
        } catch (SefazUnavailable) {
            return $this->toContingency($doc, $settings, $order, $payments, $cpf);
        }
    }

    /**
     * @throws SefazUnavailable
     */
    private function sendSigned(FiscalDocument $doc, CompanyFiscalSetting $settings, string $signed, ?Tools $tools = null): FiscalDocument
    {
        $tools ??= $this->tools($settings);
        $doc->increment('attempts');

        try {
            $response = $tools->sefazEnviaLote([$signed], (string) $doc->id, 1);
        } catch (Throwable $e) {
            Log::warning('NFC-e: SEFAZ indisponível', ['document' => $doc->id, 'company_id' => $doc->company_id, 'error' => $e->getMessage()]);

            if ($doc->status === FiscalDocument::STATUS_CONTINGENCY) {
                return $doc; // continua em contingência; tenta de novo depois
            }

            throw new SefazUnavailable($e->getMessage(), 0, $e);
        }

        $std = (new Standardize($response))->toStd();
        $lot = (string) ($std->cStat ?? '');
        $prot = $std->protNFe->infProt ?? null;
        $cStat = (string) ($prot->cStat ?? $lot);
        $message = (string) ($prot->xMotivo ?? $std->xMotivo ?? 'Sem resposta');

        if (in_array($cStat, self::AUTHORIZED, true)) {
            $doc->update([
                'status' => FiscalDocument::STATUS_AUTHORIZED,
                'xml' => Complements::toAuthorize($signed, $response),
                'protocol' => (string) $prot->nProt,
                'status_code' => $cStat,
                'status_message' => mb_substr($message, 0, 500),
                'authorized_at' => now(),
                'qr_code_url' => $this->qrCodeOf($signed),
                'consult_url' => $this->consultUrlOf($signed),
            ]);

            return $doc->refresh();
        }

        if (in_array($cStat, self::DUPLICATED, true)) {
            return $this->recoverDuplicated($doc, $settings, $signed, $tools, $cStat, $message);
        }

        // Lote não processado por instabilidade (ex.: 108/109 serviço paralisado).
        if (in_array($lot, ['108', '109'], true) && $doc->status !== FiscalDocument::STATUS_CONTINGENCY) {
            throw new SefazUnavailable($message);
        }

        if ($doc->status === FiscalDocument::STATUS_CONTINGENCY) {
            // Nota já entregue ao cliente em contingência e recusada depois:
            // precisa de atenção (corrigir e reenviar).
            $doc->update(['status_code' => $cStat, 'status_message' => mb_substr('Rejeitada ao transmitir: '.$message, 0, 500)]);

            return $this->reject($doc, $cStat, $message);
        }

        return $this->reject($doc, $cStat, $message);
    }

    /**
     * Rejeição por duplicidade: a SEFAZ já tem esta nota (a resposta
     * anterior se perdeu). Consulta pela chave e recupera o protocolo.
     */
    private function recoverDuplicated(FiscalDocument $doc, CompanyFiscalSetting $settings, string $signed, Tools $tools, string $cStat, string $message): FiscalDocument
    {
        try {
            $response = $tools->sefazConsultaChave($this->keyOf($signed));
            $std = (new Standardize($response))->toStd();

            if (in_array((string) ($std->protNFe->infProt->cStat ?? ''), self::AUTHORIZED, true)) {
                $doc->update([
                    'status' => FiscalDocument::STATUS_AUTHORIZED,
                    'xml' => Complements::toAuthorize($signed, $response),
                    'protocol' => (string) $std->protNFe->infProt->nProt,
                    'status_code' => (string) $std->protNFe->infProt->cStat,
                    'status_message' => 'Autorizada (recuperada após duplicidade)',
                    'authorized_at' => now(),
                    'qr_code_url' => $this->qrCodeOf($signed),
                    'consult_url' => $this->consultUrlOf($signed),
                ]);

                return $doc->refresh();
            }
        } catch (Throwable $e) {
            Log::warning('NFC-e: falha ao consultar duplicidade', ['document' => $doc->id, 'company_id' => $doc->company_id, 'error' => $e->getMessage()]);
        }

        return $this->reject($doc, $cStat, $message);
    }

    private function toContingency(FiscalDocument $doc, CompanyFiscalSetting $settings, Order $order, array $payments, ?string $cpf): FiscalDocument
    {
        $issuedAt = now();
        $xml = $this->builder->build($settings, $order, $payments, $doc->series, $doc->number, $issuedAt, true, $cpf);
        $signed = $this->tools($settings)->signNFe($xml);

        $doc->update([
            'status' => FiscalDocument::STATUS_CONTINGENCY,
            'contingency' => true,
            'xml' => $signed,
            'access_key' => $this->keyOf($signed),
            'issued_at' => $issuedAt,
            'status_message' => 'Emitida em contingência offline. Será transmitida automaticamente.',
            'qr_code_url' => $this->qrCodeOf($signed),
            'consult_url' => $this->consultUrlOf($signed),
        ]);

        return $doc->refresh();
    }

    private function reject(FiscalDocument $doc, string $code, string $message): FiscalDocument
    {
        Log::warning('NFC-e rejeitada', ['document' => $doc->id, 'company_id' => $doc->company_id, 'cStat' => $code, 'message' => $message]);

        $doc->update([
            'status' => FiscalDocument::STATUS_REJECTED,
            'status_code' => mb_substr($code, 0, 5),
            'status_message' => mb_substr($message, 0, 500),
        ]);

        return $doc->refresh();
    }

    // ------------------------------------------------------------------
    // Cancelamento
    // ------------------------------------------------------------------

    /**
     * Pode cancelar? Devolve null se pode, ou o motivo de não poder.
     */
    public function cancelBlocker(FiscalDocument $doc): ?string
    {
        if ($doc->status === FiscalDocument::STATUS_CANCELLED) {
            return null;
        }

        if (in_array($doc->status, [FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_PENDING], true)) {
            return null; // não tem valor fiscal: nada a cancelar na SEFAZ
        }

        $window = (int) ($this->settingsFor($doc->company)?->cancel_window_minutes ?? 30);
        $issuedAt = $doc->issued_at ?? $doc->created_at;

        if ($issuedAt->diffInMinutes(now()) > $window) {
            return "O prazo para cancelar a NFC-e ({$window} minutos) já passou. O cancelamento precisa ser feito no portal da SEFAZ (cancelamento extemporâneo).";
        }

        return null;
    }

    public function cancel(FiscalDocument $doc, string $reason): FiscalDocument
    {
        if ($blocker = $this->cancelBlocker($doc)) {
            throw ValidationException::withMessages(['nfce' => $blocker]);
        }

        if (in_array($doc->status, [FiscalDocument::STATUS_CANCELLED, FiscalDocument::STATUS_REJECTED, FiscalDocument::STATUS_PENDING], true)) {
            if ($doc->status !== FiscalDocument::STATUS_CANCELLED) {
                $doc->update(['status' => FiscalDocument::STATUS_CANCELLED, 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 255)]);
            }

            return $doc->refresh();
        }

        $settings = $this->settingsFor($doc->company);

        // Em contingência e ainda não transmitida: precisa transmitir antes de cancelar.
        if ($doc->status === FiscalDocument::STATUS_CONTINGENCY) {
            $doc = $this->retry($doc);

            if ($doc->status !== FiscalDocument::STATUS_AUTHORIZED) {
                throw ValidationException::withMessages(['nfce' => 'A NFC-e desta venda foi emitida em contingência e ainda não foi transmitida. Aguarde a conexão com a SEFAZ voltar para cancelar.']);
            }
        }

        $justification = mb_substr(str_pad(trim($reason), 15, '.'), 0, 255);

        try {
            $tools = $this->tools($settings);
            $response = $tools->sefazCancela($doc->access_key, $justification, $doc->protocol);
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['nfce' => 'Sem comunicação com a SEFAZ para cancelar a NFC-e. Tente de novo em instantes.']);
        }

        $std = (new Standardize($response))->toStd();
        $event = $std->retEvento->infEvento ?? null;
        $cStat = (string) ($event->cStat ?? $std->cStat ?? '');

        if (! in_array($cStat, ['135', '155'], true)) {
            throw ValidationException::withMessages(['nfce' => 'A SEFAZ recusou o cancelamento: '.($event->xMotivo ?? $std->xMotivo ?? 'erro desconhecido')]);
        }

        $doc->update([
            'status' => FiscalDocument::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancel_protocol' => (string) ($event->nProt ?? ''),
            'cancel_reason' => mb_substr($reason, 0, 255),
            'cancel_xml' => $this->eventXml($tools, $response),
        ]);

        return $doc->refresh();
    }

    /** XML do evento de cancelamento com o protocolo (guarda obrigatória). */
    private function eventXml(Tools $tools, string $response): ?string
    {
        try {
            return Complements::toAuthorize($tools->lastRequest, $response);
        } catch (Throwable) {
            return $response;
        }
    }

    // ------------------------------------------------------------------
    // Certificado e comunicação
    // ------------------------------------------------------------------

    /**
     * Lê o certificado A1 (.pfx/.p12). Lança ValidationException se a senha
     * estiver errada ou o arquivo for inválido.
     *
     * @return array{cnpj: ?string, holder: string, valid_until: \DateTimeInterface, expired: bool}
     */
    public function inspectCertificate(string $pfx, string $password): array
    {
        try {
            $cert = Certificate::readPfx($pfx, $password);
        } catch (Throwable) {
            throw ValidationException::withMessages(['certificate' => 'Não foi possível abrir o certificado. Confira se o arquivo é o .pfx do certificado A1 e se a senha está certa.']);
        }

        return [
            'cnpj' => $cert->getCnpj() ?: null,
            'holder' => (string) $cert->getCompanyName(),
            'valid_until' => $cert->getValidTo(),
            'expired' => $cert->isExpired(),
        ];
    }

    /**
     * Consulta o status do serviço da SEFAZ (teste de configuração).
     *
     * @return array{ok: bool, code: string, message: string}
     */
    public function serviceStatus(CompanyFiscalSetting $settings): array
    {
        try {
            $response = $this->tools($settings)->sefazStatus();
            $std = (new Standardize($response))->toStd();

            return ['ok' => (string) $std->cStat === '107', 'code' => (string) $std->cStat, 'message' => (string) $std->xMotivo];
        } catch (Throwable $e) {
            return ['ok' => false, 'code' => '', 'message' => $e->getMessage()];
        }
    }

    /**
     * @param  int  $model  65 = NFC-e (venda); 55 = NF-e (notas de compra, Distribuição DF-e)
     * @param  int|null  $environment  null = o ambiente configurado na loja
     */
    public function tools(CompanyFiscalSetting $settings, int $model = 65, ?int $environment = null): Tools
    {
        $config = [
            'atualizacao' => now()->format('Y-m-d H:i:s'),
            'tpAmb' => $environment ?? (int) $settings->environment,
            'razaosocial' => (string) $settings->legal_name,
            'cnpj' => preg_replace('/\D/', '', (string) $settings->cnpj),
            'siglaUF' => strtoupper((string) $settings->state),
            'schemes' => 'PL_009_V4',
            'versao' => '4.00',
            'CSC' => (string) $settings->csc,
            'CSCid' => (string) $settings->csc_id,
        ];

        $tools = new Tools(json_encode($config), Certificate::readPfx(base64_decode((string) $settings->certificate), (string) $settings->certificate_password));
        $tools->model($model);

        // Em testes, a comunicação com a SEFAZ é simulada.
        if (app()->bound(SoapInterface::class)) {
            $tools->loadSoapClass(app(SoapInterface::class));
        }

        return $tools;
    }

    // ------------------------------------------------------------------
    // Auxiliares
    // ------------------------------------------------------------------

    /**
     * @return array<int, array{method: string, amount: float}>
     */
    private function paymentsOf(Order $order): array
    {
        $payments = $order->payments()->get()
            ->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount, 'card_brand' => $p->card_brand, 'authorization_code' => $p->authorization_code])
            ->values()->all();

        return $payments ?: [['method' => $order->payment_method ?? 'cash', 'amount' => (float) $order->total_amount]];
    }

    private function keyOf(string $xml): ?string
    {
        return preg_match('/Id="NFe(\d{44})"/', $xml, $m) ? $m[1] : null;
    }

    private function qrCodeOf(string $xml): ?string
    {
        return preg_match('/<qrCode>(?:<!\[CDATA\[)?(.*?)(?:\]\]>)?<\/qrCode>/s', $xml, $m) ? html_entity_decode(trim($m[1])) : null;
    }

    private function consultUrlOf(string $xml): ?string
    {
        return preg_match('/<urlChave>(.*?)<\/urlChave>/s', $xml, $m) ? trim($m[1]) : null;
    }

    private function friendlyBuildError(Throwable $e): string
    {
        $message = $e->getMessage();

        if (str_contains($message, 'NCM')) {
            return 'Produto com NCM inválido ou vazio. Confira o cadastro fiscal dos produtos. ('.$message.')';
        }

        return 'Erro ao montar a NFC-e: '.$message;
    }
}
