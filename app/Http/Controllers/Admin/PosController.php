<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashMovement;
use App\Models\CashRegisterSession;
use App\Models\Client;
use App\Models\Company;
use App\Models\FavoredTransaction;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Rules\Barcode;
use App\Services\Fiscal\NfceService;
use App\Services\Retail\CashRegisterService;
use App\Services\Retail\PosSaleService;
use App\Services\Retail\ProductSheetImporter;
use App\Services\Stock\StockBatchService;
use App\Support\Money;
use App\Support\PixBrCode;
use App\Support\ScaleLabel;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Endpoints JSON da Frente de Caixa (PDV) do módulo Varejo.
 * Consumidos por resources/views/filament/admin/pages/point-of-sale.blade.php.
 */
class PosController extends Controller
{
    public function __construct(
        private CashRegisterService $registers,
        private PosSaleService $sales,
        private NfceService $nfce,
    ) {}

    public function state(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $register = $this->registers->currentFor($company, $request->user());

        return response()->json([
            'success' => true,
            'data' => [
                'register' => $register ? $this->formatRegister($register) : null,
                'settings' => $company->retailSettings()->toArray(),
                'fiscal' => $this->fiscalState($company),
                'pix' => $company->retailSettings()->pixEnabled(),
                'card_brands' => OrderPayment::brandOptions(),
                // Ordem pensada para o balcão: as formas mais usadas primeiro.
                'payment_methods' => collect([Order::PAYMENT_CASH, Order::PAYMENT_PIX, Order::PAYMENT_DEBIT, Order::PAYMENT_CREDIT, PosSaleService::PAYMENT_FAVORED])
                    ->reject(fn ($key) => $key === PosSaleService::PAYMENT_FAVORED && ! $company->retailSettings()->bool('allow_favored'))
                    ->map(fn ($key) => ['key' => $key, 'label' => Order::paymentOptions()[$key]])
                    ->values(),
            ],
        ]);
    }

    /**
     * Busca para o campo do PDV: código de barras exato primeiro (leitor),
     * depois nome. Só produtos ativos da própria loja.
     */
    public function products(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $term = trim((string) $request->query('q', ''));

        if ($term === '') {
            return response()->json(['success' => true, 'data' => [], 'exact' => false]);
        }

        $byBarcode = Product::findByBarcode($company->id, $term);

        if ($byBarcode && $byBarcode->active) {
            return response()->json(['success' => true, 'data' => [$this->formatProduct($byBarcode)], 'exact' => true]);
        }

        // Etiqueta da balança: o produto vem pelo código de balança e o peso/preço da própria etiqueta.
        if ($scaleLine = $this->scaleLine($company, $term)) {
            return response()->json(['success' => true, 'data' => [$scaleLine], 'exact' => true]);
        }

        $products = Product::where('company_id', $company->id)
            ->where('active', true)
            ->where(function ($q) use ($term) {
                $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%')
                    ->orWhere('barcode', 'like', str_replace(['%', '_'], ['\%', '\_'], $term).'%');
            })
            ->orderBy('name')
            ->limit(12)
            ->get();

        return response()->json([
            'success' => true,
            'data' => $products->map(fn (Product $p) => $this->formatProduct($p))->values(),
            'exact' => false,
        ]);
    }

    public function clients(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $term = trim((string) $request->query('q', ''));

        $clients = Client::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
            ->when($term !== '', fn ($q) => $q->where('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%'))
            ->orderBy('name')
            ->limit(10)
            ->get(['uuid', 'name', 'phone']);

        return response()->json(['success' => true, 'data' => $clients]);
    }

    public function openRegister(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $data = $request->validate(['opening_amount' => ['required', 'numeric', 'min:0', 'max:1000000']]);

        $register = $this->registers->open($company, $request->user(), (float) $data['opening_amount']);

        return response()->json(['success' => true, 'data' => $this->formatRegister($register), 'message' => 'Caixa aberto.'], 201);
    }

    public function closeRegister(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $data = $request->validate([
            'counted_cash_amount' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $register = $this->registers->currentFor($company, $request->user());
        abort_unless($register, 422, 'Nenhum caixa aberto.');

        $closed = $this->registers->close($register, (float) $data['counted_cash_amount'], $data['notes'] ?? null);

        return response()->json(['success' => true, 'data' => $this->formatRegister($closed), 'message' => 'Caixa fechado.']);
    }

    public function sell(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:300'],
            'items.*.product' => ['required_without:items.*.label', 'nullable', 'string'],
            'items.*.quantity' => ['required_without:items.*.label', 'nullable', 'numeric', 'min:0.001', 'max:9999'],
            'items.*.label' => ['nullable', 'string', 'regex:/^\d{13}$/'],
            'payments' => ['required_without:payment_method', 'array', 'min:1', 'max:6'],
            'payments.*.method' => ['required', 'string'],
            'payments.*.amount' => ['nullable', 'numeric', 'min:0.01', 'max:1000000'],
            'payments.*.card_brand' => ['nullable', 'string', 'in:'.implode(',', array_keys(OrderPayment::CARD_BRANDS))],
            'payments.*.nsu' => ['nullable', 'string', 'max:40'],
            'payments.*.authorization_code' => ['nullable', 'string', 'max:40'],
            'payments.*.pix_txid' => ['nullable', 'string', 'max:25', 'regex:/^[A-Za-z0-9]+$/'],
            'payment_method' => ['nullable', 'string'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'received_amount' => ['nullable', 'numeric', 'min:0'],
            'client' => ['nullable', 'string'],
            'client_name' => ['nullable', 'string', 'max:120'],
            'cpf' => ['nullable', 'string', 'max:14'],
        ]);

        $fiscalActive = $this->nfce->isActive($company);
        $cpf = $this->normalizeCpf($data['cpf'] ?? null);

        if ($fiscalActive) {
            $products = Product::where('company_id', $company->id)
                ->whereIn('id', $this->sales->productIdsFor($company, $data['items']))
                ->get(['id', 'name', 'ncm']);

            if ($missing = $this->nfce->productsMissingFiscalData($products)) {
                throw ValidationException::withMessages([
                    'items' => 'Sem NCM no cadastro (a NFC-e seria recusada): '.implode(', ', $missing).'. Cadastre o NCM e lance de novo.',
                ]);
            }
        }

        try {
            $order = $this->sales->sell($company, $request->user(), $data);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Falha ao registrar venda no PDV', ['message' => $e->getMessage(), 'company_id' => $company->id]);

            return response()->json(['success' => false, 'message' => 'Não foi possível registrar a venda. Tente de novo.'], 500);
        }

        // A venda já está gravada; a nota nunca desfaz a venda. Sem SEFAZ,
        // sai em contingência; erro de cadastro fica como rejeitada para corrigir.
        $fiscal = null;
        if ($fiscalActive) {
            try {
                $fiscal = $this->nfce->issue($order, $cpf);
            } catch (\Throwable $e) {
                Log::error('NFC-e: falha inesperada ao emitir', ['order_id' => $order->id, 'company_id' => $company->id, 'error' => $e->getMessage()]);
            }
        }

        // SEFAZ respondeu: aproveita para mandar as notas que ficaram em
        // contingência (sem depender só do cron), depois de responder ao caixa.
        if ($fiscal?->status === FiscalDocument::STATUS_AUTHORIZED) {
            $this->transmitPendingAfterResponse($company);
        }

        $register = $this->registers->currentFor($company, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Venda registrada.',
            'data' => [
                'order' => [
                    'uuid' => $order->uuid,
                    'number' => $order->id,
                    'total_amount' => (float) $order->total_amount,
                    'change_amount' => $order->change_amount !== null ? (float) $order->change_amount : null,
                    'payment_method' => $order->payment_method,
                    'payments' => $order->payments->map(fn ($p) => ['method' => $p->method, 'amount' => (float) $p->amount])->values(),
                    'receipt_url' => $fiscal?->isValidForCustomer()
                        ? route('admin.pos.danfce', ['company' => $company->uuid, 'document' => $fiscal->uuid])
                        : route('admin.pos.receipt', ['company' => $company->uuid, 'order' => $order->uuid]),
                ],
                'fiscal' => $fiscalActive ? $this->formatFiscal($fiscal) : null,
                'register' => $register ? $this->formatRegister($register) : null,
            ],
        ], 201);
    }

    public function movement(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $data = $request->validate([
            'type' => ['required', 'in:'.CashMovement::TYPE_WITHDRAWAL.','.CashMovement::TYPE_SUPPLY],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $register = $this->registers->currentFor($company, $request->user());
        abort_unless($register, 422, 'Nenhum caixa aberto.');

        $movement = $this->registers->addMovement($register, $request->user(), $data['type'], (float) $data['amount'], $data['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => CashMovement::typeLabels()[$movement->type].' registrada.',
            'data' => ['register' => $this->formatRegister($register->refresh())],
        ], 201);
    }

    public function cancelSale(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $data = $request->validate([
            'number' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $order = $this->sales->cancel($company, $request->user(), (int) $data['number'], $data['reason']);
        $register = $this->registers->currentFor($company, $request->user());

        return response()->json([
            'success' => true,
            'message' => "Venda #{$order->id} cancelada.",
            'data' => [
                'order' => ['number' => $order->id, 'total_amount' => (float) $order->total_amount],
                'register' => $register ? $this->formatRegister($register) : null,
            ],
        ]);
    }

    /**
     * QR do Pix (copia e cola com valor) para o cliente pagar no caixa.
     */
    public function pix(Request $request, Company $company): JsonResponse
    {
        $this->authorizeRetail($company);

        $data = $request->validate(['amount' => ['required', 'numeric', 'min:0.01', 'max:1000000']]);
        $settings = $company->retailSettings();

        if (! $settings->pixEnabled()) {
            throw ValidationException::withMessages(['amount' => 'Pix não configurado. Cadastre a chave em Configurações → Módulo Varejo.']);
        }

        // Identificador para achar o Pix no extrato: PDV + data/hora + aleatório (até 25 caracteres).
        $txid = 'PDV'.now()->format('ymdHis').strtoupper(Str::random(6));
        $payload = PixBrCode::payload(
            $settings->pixKey()['key'],
            (string) $settings->get('pix_merchant_name'),
            (string) $settings->get('pix_merchant_city'),
            (float) $data['amount'],
            $txid,
        );

        $svg = (new QRCode(new QROptions([
            'outputType' => 'svg',
            'outputBase64' => false,
            'addQuietzone' => true,
            'eccLevel' => EccLevel::M,
        ])))->render($payload);

        return response()->json(['success' => true, 'data' => [
            'payload' => $payload,
            'txid' => $txid,
            'amount' => round((float) $data['amount'], 2),
            'svg' => $svg,
            'receiver' => $settings->get('pix_merchant_name'),
        ]]);
    }

    /**
     * DANFCE: o cupom da NFC-e (80 mm) com QR Code de consulta.
     */
    public function danfce(Company $company, FiscalDocument $document): View
    {
        $this->authorizeRetail($company);
        abort_unless($document->company_id === $company->id, 404);

        $order = $document->order?->load('items.product', 'payments');
        abort_unless($order, 404);

        return view('retail.danfce', [
            'company' => $company,
            'document' => $document,
            'order' => $order,
            'settings' => $this->nfce->settingsFor($company),
            'cpf' => preg_match('/<dest>.*?<CPF>(\d{11})<\/CPF>/s', (string) $document->xml, $m) ? $m[1] : null,
            'qrSvg' => $document->qr_code_url
                ? (new QRCode(new QROptions(['outputType' => 'svg', 'outputBase64' => false, 'addQuietzone' => false])))->render($document->qr_code_url)
                : null,
        ]);
    }

    public function receipt(Company $company, Order $order): View
    {
        $this->authorizeRetail($company);
        abort_unless($order->company_id === $company->id, 404);

        return view('retail.receipt', [
            'company' => $company,
            'order' => $order->load('items.product', 'client', 'payments'),
            'settings' => $company->retailSettings(),
            'paymentLabel' => Order::paymentOptions()[$order->payment_method] ?? $order->payment_method,
            'favoredClientName' => FavoredTransaction::where('company_id', $company->id)->where('order_id', $order->id)->value('client_name'),
        ]);
    }

    /** Cupom para testar a impressora: bordas do papel, acentos, valores e QR Code. */
    public function testPrint(Company $company): View
    {
        $this->authorizeRetail($company);

        return view('retail.test-print', [
            'company' => $company,
            'qrSvg' => (new QRCode(new QROptions(['outputType' => 'svg', 'outputBase64' => false, 'addQuietzone' => false])))
                ->render('Comere: QR Code impresso e lido com sucesso.'),
        ]);
    }

    public function importTemplate(): Response
    {
        return response(ProductSheetImporter::templateXlsx(), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="modelo-produtos.xlsx"',
        ]);
    }

    private function fiscalState(Company $company): array
    {
        $settings = $this->nfce->settingsFor($company);
        $contingency = FiscalDocument::where('company_id', $company->id)
            ->where('status', FiscalDocument::STATUS_CONTINGENCY)
            ->count();

        if ($contingency && $settings?->canIssue()) {
            $this->transmitPendingAfterResponse($company);
        }

        return [
            'active' => (bool) $settings?->canIssue(),
            'environment' => $settings?->environment,
            'pending' => FiscalDocument::where('company_id', $company->id)
                ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_REJECTED])
                ->count(),
        ];
    }

    private function transmitPendingAfterResponse(Company $company): void
    {
        $hasPending = FiscalDocument::where('company_id', $company->id)
            ->whereIn('status', [FiscalDocument::STATUS_CONTINGENCY, FiscalDocument::STATUS_PENDING])
            ->exists();

        if ($hasPending) {
            app()->terminating(fn () => app(NfceService::class)->transmitPending($company, 10));
        }
    }

    private function formatFiscal(?FiscalDocument $doc): array
    {
        if (! $doc) {
            return ['status' => 'error', 'message' => 'A NFC-e não foi emitida. Veja em Notas Fiscais (NFC-e).'];
        }

        return [
            'status' => $doc->status,
            'number' => $doc->number,
            'series' => $doc->series,
            'access_key' => $doc->access_key,
            'message' => match ($doc->status) {
                FiscalDocument::STATUS_AUTHORIZED => 'NFC-e nº '.$doc->number.' autorizada.',
                FiscalDocument::STATUS_CONTINGENCY => 'NFC-e nº '.$doc->number.' emitida em contingência (sem internet/SEFAZ). Será transmitida sozinha.',
                default => 'NFC-e não autorizada: '.$doc->status_message,
            },
        ];
    }

    /** CPF só com números, ou null. Recusa CPF inválido. */
    private function normalizeCpf(?string $cpf): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $cpf);

        if ($digits === '') {
            return null;
        }

        if (! self::validCpf($digits)) {
            throw ValidationException::withMessages(['cpf' => 'CPF inválido.']);
        }

        return $digits;
    }

    public static function validCpf(string $cpf): bool
    {
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $cpf[$i] * (($t + 1) - $i);
            }
            if ((int) $cpf[$t] !== ((10 * $sum) % 11) % 10) {
                return false;
            }
        }

        return true;
    }

    private function authorizeRetail(Company $company): void
    {
        abort_unless(auth()->user()?->canAccessTenant($company), 403);
        abort_unless($company->isRetail(), 403, 'O módulo Varejo não está ativo para esta loja.');
    }

    /**
     * Lê uma etiqueta de balança: devolve o produto com o peso e o total da
     * etiqueta (o PDV mostra; o servidor recalcula tudo pela etiqueta na venda).
     */
    private function scaleLine(Company $company, string $term): ?array
    {
        $scale = $company->retailSettings()->scaleLabel();
        $label = $scale?->parse($term);

        if (! $label) {
            return null;
        }

        $product = Product::where('company_id', $company->id)->where('scale_code', $label['code'])->where('active', true)->first();

        if (! $product) {
            throw ValidationException::withMessages(['q' => "Etiqueta da balança com código {$label['code']}, mas nenhum produto ativo tem esse código de balança."]);
        }

        $price = round($product->salePrice(), 2);

        if ($scale->valueType === ScaleLabel::VALUE_WEIGHT) {
            $quantity = $label['value'];
            $total = Money::lineTotal($price, $quantity);
        } else {
            if ($price <= 0) {
                throw ValidationException::withMessages(['q' => "\"{$product->name}\" está sem preço de venda."]);
            }
            $total = $label['value'];
            $quantity = max(0.001, round($total / $price, 3));
        }

        return $this->formatProduct($product) + ['scale' => ['label' => $term, 'quantity' => $quantity, 'total' => $total]];
    }

    private function formatProduct(Product $product): array
    {
        return [
            'uuid' => $product->uuid,
            'name' => $product->name,
            'unit_type' => $product->unit_type ?: Product::UNIT,
            'barcode' => $product->barcode,
            'price' => $product->salePrice(),
            'favored_price' => $product->favored_price !== null && (float) $product->favored_price > 0 ? (float) $product->favored_price : null,
            'stock' => round((float) $product->quantity, 3),
            'image_url' => $product->image ? asset('storage/'.$product->image) : null,
            'fiscal_ok' => (bool) preg_match('/^\d{8}$/', (string) $product->ncm),
            // Validade: o lote que sai agora (FEFO) já venceu? O PDV avisa o operador.
            'expired_batch' => app(StockBatchService::class)->expiredBatchOf($product)?->expires_at?->format('d/m/Y'),
            'barcode_is_gtin' => $product->barcode ? Barcode::looksLikeGtin($product->barcode) : false,
        ];
    }

    private function formatRegister(CashRegisterSession $register): array
    {
        $summary = $register->isOpen() ? $this->registers->summary($register) : [
            'opening_amount' => (float) $register->opening_amount,
            'supplies_amount' => (float) $register->supplies_amount,
            'withdrawals_amount' => (float) $register->withdrawals_amount,
            'totals_by_payment_method' => $register->totals_by_payment_method ?? [],
            'sales_total' => round(array_sum($register->totals_by_payment_method ?? []), 2),
            'sales_count' => $register->sales_count,
            'expected_cash_amount' => (float) $register->expected_cash_amount,
        ];

        return array_merge($summary, [
            'uuid' => $register->uuid,
            'status' => $register->status,
            'opened_at' => $register->opened_at?->toIso8601String(),
            'closed_at' => $register->closed_at?->toIso8601String(),
            'counted_cash_amount' => $register->counted_cash_amount !== null ? (float) $register->counted_cash_amount : null,
            'difference_amount' => $register->difference_amount !== null ? (float) $register->difference_amount : null,
            'report_url' => route('admin.pos.register.report', ['company' => $register->company->uuid, 'session' => $register->uuid]),
        ]);
    }

    /**
     * Relatório do caixa para imprimir (80 mm): fechamento ou, com o caixa
     * aberto, a leitura parcial.
     */
    public function registerReport(Company $company, CashRegisterSession $session): View
    {
        $this->authorizeRetail($company);
        abort_unless($session->company_id === $company->id, 404);

        $session->load('user:id,name', 'movements.user:id,name');

        return view('retail.register-report', [
            'company' => $company,
            'session' => $session,
            'summary' => $this->formatRegister($session),
            'labels' => Order::paymentOptions(),
        ]);
    }
}
