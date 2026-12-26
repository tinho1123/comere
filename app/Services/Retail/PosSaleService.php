<?php

namespace App\Services\Retail;

use App\Models\Client;
use App\Models\Company;
use App\Models\FavoredTransaction;
use App\Models\FiscalDocument;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\User;
use App\Services\Fiscal\NfceService;
use App\Services\Stock\StockBatchService;
use App\Support\Money;
use App\Support\Permission;
use App\Support\ScaleLabel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Venda de balcão feita pela Frente de Caixa (PDV) do módulo Varejo.
 *
 * O navegador manda só o que foi bipado (produto + quantidade), a forma de
 * pagamento e, quando houver, desconto, valor recebido e cliente do fiado.
 * Preço, estoque e regras do módulo são sempre conferidos aqui, nunca
 * confiando nos valores que vêm da tela.
 */
class PosSaleService
{
    public const PAYMENT_FAVORED = 'favored';

    public function __construct(
        private CashRegisterService $registers,
        private NfceService $nfce,
        private StockBatchService $batches,
        private ManagerApproval $approval,
    ) {}

    /**
     * @param  array{items: array<int, array{product: string, quantity: int}>, payments?: array<int, array{method: string, amount?: float|null}>, payment_method?: string, discount_amount?: float|null, received_amount?: float|null, client?: string|null, client_name?: string|null}  $data
     */
    public function sell(Company $company, User $user, array $data): Order
    {
        $settings = $company->retailSettings();
        $tenders = $this->normalizeTenders($data);
        $methods = array_unique(array_column($tenders, 'method'));
        $paymentMethod = count($methods) === 1 ? $methods[0] : null;

        $register = $this->registers->currentFor($company, $user);

        if (! $register && $settings->bool('require_open_register')) {
            throw ValidationException::withMessages(['register' => 'Abra o caixa antes de vender.']);
        }

        $isFavored = in_array(self::PAYMENT_FAVORED, $methods, true);

        if ($isFavored && count($methods) > 1) {
            throw ValidationException::withMessages(['payments' => 'Fiado não pode ser combinado com outra forma de pagamento.']);
        }
        $client = null;
        $clientName = null;

        if ($isFavored) {
            if (! $settings->bool('allow_favored')) {
                throw ValidationException::withMessages(['payment_method' => 'Venda fiado está desativada nas configurações do Varejo.']);
            }

            [$client, $clientName] = $this->resolveFavoredClient($company, $data);
        }

        $requested = $this->normalizeItems($company, $data['items'] ?? []);

        return DB::transaction(function () use ($company, $user, $data, $settings, $tenders, $paymentMethod, $register, $isFavored, $client, $clientName, $requested) {
            $products = Product::where('company_id', $company->id)
                ->whereIn('id', array_unique(array_column($requested, 'product_id')))
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lines = [];
            $perProduct = [];
            foreach ($requested as $item) {
                $product = $products->get($item['product_id']);

                if (! $product || ! $product->active) {
                    throw ValidationException::withMessages(['items' => 'Um dos produtos não está mais disponível. Remova e bipe de novo.']);
                }

                $lines[] = $line = $this->priceLine($product, $item, $isFavored, $settings->scaleLabel());
                $perProduct[$product->id] = round(($perProduct[$product->id] ?? 0) + $line['quantity'], 3);
            }

            if ($settings->bool('block_without_stock')) {
                foreach ($perProduct as $productId => $quantity) {
                    $product = $products->get($productId);

                    if (! $product->hasSufficientStock($quantity)) {
                        throw ValidationException::withMessages([
                            'items' => "Estoque insuficiente para \"{$product->name}\". Disponível: {$product->formatQuantity()}.",
                        ]);
                    }
                }
            }

            $subtotal = round(array_sum(array_column($lines, 'total')), 2);
            $discount = $this->validatedDiscount((float) ($data['discount_amount'] ?? 0), $subtotal, $settings->maxDiscountPercent());
            // Acima do desconto livre, só quem tem a permissão (ou com a senha de quem tem).
            $discountAuthorizer = $discount > round($subtotal * $settings->freeDiscountPercent() / 100, 2)
                ? $this->approval->require($company, $user, $data[ManagerApproval::FIELD] ?? null, Permission::POS_DISCOUNT, 'dar este desconto')
                : null;
            // Acréscimo por forma de pagamento (cadastro do produto) só vale
            // quando a venda é paga numa forma só.
            $surcharge = ($isFavored || $paymentMethod === null) ? 0.0 : round(array_sum(array_map(
                fn ($line) => $line['product']->getSurchargeFor($paymentMethod, $line['total'], $line['quantity']),
                $lines
            )), 2);
            $total = round($subtotal - $discount + $surcharge, 2);

            [$applied, $received, $change] = $this->resolvePayments($tenders, $total);

            $order = Order::create([
                // O caixa manda o identificador da venda: se a mesma venda chegar de novo
                // (queda de conexão na hora de finalizar), o banco recusa a duplicata.
                'uuid' => $data['sale_uuid'] ?? (string) Str::uuid(),
                'company_id' => $company->id,
                'cash_register_session_id' => $register?->id,
                'client_id' => $client?->id,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'discount_authorized_by_user_id' => $discountAuthorizer?->id,
                'fee_amount' => $surcharge,
                'total_amount' => $total,
                'received_amount' => $received,
                'change_amount' => $change,
                'status' => Order::STATUS_DELIVERED,
                'channel' => Order::CHANNEL_PRESENTIAL,
                'payment_method' => $this->mainMethod($applied),
                'notes' => 'PDV'.($user->name ? ' — '.$user->name : ''),
                'confirmed_at' => now(),
                'shipped_at' => now(),
                'delivered_at' => now(),
            ]);

            // Fator para repartir o desconto da venda entre os itens do fiado,
            // para que a soma das dívidas bata com o total cobrado.
            $favoredFactor = $subtotal > 0 ? ($subtotal - $discount) / $subtotal : 1;

            foreach ($lines as $line) {
                /** @var Product $product */
                $product = $line['product'];

                $orderItem = OrderItem::create([
                    'uuid' => (string) Str::uuid(),
                    'order_id' => $order->id,
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'cost' => $product->cost,
                    'discount_percent' => 0,
                    'discount_amount' => 0,
                    'total_amount' => $line['total'],
                ]);

                Product::decrementStockSafely($product->id, $line['quantity']);
                $this->batches->consume($product, (float) $line['quantity'], $orderItem);

                if ($isFavored) {
                    $favoredTotal = round($line['total'] * $favoredFactor, 2);

                    FavoredTransaction::create([
                        'company_id' => $company->id,
                        'client_id' => $client?->id,
                        'client_name' => $clientName,
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'quantity' => $line['quantity'],
                        'amount' => $line['unit_price'],
                        'total_amount' => $favoredTotal,
                        'favored_total' => $favoredTotal,
                        'favored_paid_amount' => 0,
                        'order_id' => $order->id,
                        'due_date' => now()->addDays($settings->favoredDueDays()),
                        'active' => true,
                    ]);
                }
            }

            foreach ($applied as $method => $amount) {
                OrderPayment::create([
                    'company_id' => $company->id,
                    'order_id' => $order->id,
                    'method' => $method,
                    'amount' => $amount,
                ] + $this->paymentDetails($tenders, $method));
            }

            return $order->load('items', 'payments');
        });
    }

    /**
     * Cancela uma venda já finalizada no PDV, pelo número dela.
     *
     * Só vale para venda do caixa que o operador está com aberto — depois do
     * fechamento a conferência já foi feita e o estorno tem que ser tratado
     * fora do PDV. Devolve o estoque e desfaz o fiado (se ainda não houve
     * pagamento dele).
     */
    public function cancel(Company $company, User $user, int $orderNumber, string $reason, ?User $authorizedBy = null): Order
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Informe o motivo do cancelamento.']);
        }

        $register = $this->registers->currentFor($company, $user);

        if (! $register) {
            throw ValidationException::withMessages(['register' => 'Só dá para cancelar venda do caixa aberto.']);
        }

        return DB::transaction(function () use ($company, $user, $register, $orderNumber, $reason, $authorizedBy) {
            $order = Order::where('company_id', $company->id)
                ->whereKey($orderNumber)
                ->lockForUpdate()
                ->first();

            if (! $order || $order->cash_register_session_id !== $register->id) {
                throw ValidationException::withMessages(['order' => "Venda #{$orderNumber} não encontrada neste caixa."]);
            }

            if ($order->status === Order::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['order' => "A venda #{$orderNumber} já está cancelada."]);
            }

            $favored = FavoredTransaction::where('company_id', $company->id)->where('order_id', $order->id)->get();

            if ($favored->contains(fn ($t) => (float) $t->favored_paid_amount > 0)) {
                throw ValidationException::withMessages(['order' => 'O cliente já pagou parte deste fiado. Acerte pela tela de Fiado.']);
            }

            // Cancela a NFC-e na SEFAZ antes de mexer na venda: se a SEFAZ
            // recusar (ex.: prazo de 30 minutos no RJ), nada é alterado.
            $fiscal = FiscalDocument::where('company_id', $company->id)
                ->where('order_id', $order->id)
                ->where('status', '!=', FiscalDocument::STATUS_CANCELLED)
                ->latest('id')
                ->first();

            if ($fiscal) {
                $this->nfce->cancel($fiscal, $reason);
            }

            foreach ($order->items as $item) {
                if ($item->product_id) {
                    $this->batches->restoreOrderItem($item);
                    Product::restoreStock($item->product_id, (float) $item->quantity);
                }
            }

            FavoredTransaction::whereIn('id', $favored->pluck('id'))->delete();

            $order->update([
                'status' => Order::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => mb_substr($reason, 0, 255),
                'cancelled_by_user_id' => $user->id,
                'cancel_authorized_by_user_id' => $authorizedBy?->id,
            ]);

            return $order;
        });
    }

    /**
     * @return array<string, int> uuid do produto => quantidade somada
     */
    /**
     * Itens do PDV na ordem em que foram lançados. Produto comum repetido é
     * somado na primeira linha; cada etiqueta de balança é uma linha própria
     * (peso e preço dela).
     *
     * @return array<int, array{product_id: int, quantity: float, label: ?array{code: int, value: float, raw: string}}>
     */
    public function normalizeItems(Company $company, array $items): array
    {
        $scale = $company->retailSettings()->scaleLabel();
        $uuids = collect($items)->pluck('product')->filter()->map(fn ($u) => (string) $u)->unique()->values();
        $byUuid = $uuids->isEmpty() ? collect() : Product::where('company_id', $company->id)->whereIn('uuid', $uuids)->get(['id', 'uuid', 'name', 'unit_type'])->keyBy('uuid');

        $lines = [];
        $merged = [];

        foreach ($items as $item) {
            $raw = trim((string) ($item['label'] ?? ''));

            if ($raw !== '') {
                $label = $scale?->parse($raw);

                if (! $label) {
                    throw ValidationException::withMessages(['items' => "Etiqueta de balança inválida ({$raw}). Bipe de novo ou confira a configuração da balança."]);
                }

                $productId = Product::where('company_id', $company->id)->where('scale_code', $label['code'])->value('id');

                if (! $productId) {
                    throw ValidationException::withMessages(['items' => "Nenhum produto com o código de balança {$label['code']}."]);
                }

                $lines[] = ['product_id' => $productId, 'quantity' => 0.0, 'label' => $label + ['raw' => $raw]];

                continue;
            }

            $product = $byUuid->get((string) ($item['product'] ?? ''));
            $quantity = round((float) ($item['quantity'] ?? 0), 3);

            if (! $product) {
                throw ValidationException::withMessages(['items' => 'Um dos produtos não está mais disponível. Remova e bipe de novo.']);
            }

            if ($quantity <= 0) {
                continue;
            }

            if (! $product->isWeighed() && fmod($quantity, 1.0) !== 0.0) {
                throw ValidationException::withMessages(['items' => "\"{$product->name}\" é vendido por unidade: a quantidade tem que ser inteira."]);
            }

            if (isset($merged[$product->id])) {
                $lines[$merged[$product->id]]['quantity'] = round($lines[$merged[$product->id]]['quantity'] + $quantity, 3);

                continue;
            }

            $merged[$product->id] = count($lines);
            $lines[] = ['product_id' => $product->id, 'quantity' => $quantity, 'label' => null];
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['items' => 'Bipe pelo menos um produto.']);
        }

        return $lines;
    }

    /** IDs dos produtos de uma lista de itens do PDV (inclui as etiquetas de balança). */
    public function productIdsFor(Company $company, array $items): array
    {
        return array_values(array_unique(array_column($this->normalizeItems($company, $items), 'product_id')));
    }

    /**
     * Preço de uma linha. Etiqueta com preço: o total é o da etiqueta e o
     * peso sai dele. Etiqueta com peso: total = peso × preço do quilo.
     *
     * @return array{product: Product, quantity: float, unit_price: float, total: float}
     */
    private function priceLine(Product $product, array $item, bool $isFavored, ?ScaleLabel $scale): array
    {
        $favoredPrice = ($isFavored && (float) $product->favored_price > 0) ? round((float) $product->favored_price, 2) : null;
        $unitPrice = $favoredPrice ?? round($product->salePrice(), 2);
        $label = $item['label'];

        if ($label === null) {
            $quantity = (float) $item['quantity'];

            return ['product' => $product, 'quantity' => $quantity, 'unit_price' => $unitPrice, 'total' => Money::lineTotal($unitPrice, $quantity)];
        }

        if ($scale?->valueType === ScaleLabel::VALUE_WEIGHT) {
            $quantity = (float) $label['value'];

            return ['product' => $product, 'quantity' => $quantity, 'unit_price' => $unitPrice, 'total' => Money::lineTotal($unitPrice, $quantity)];
        }

        // Etiqueta com o preço: o peso é deduzido do preço do quilo.
        $regular = round($product->salePrice(), 2);

        if ($regular <= 0) {
            throw ValidationException::withMessages(['items' => "\"{$product->name}\" está sem preço de venda: não dá para calcular o peso da etiqueta."]);
        }

        $quantity = max(0.001, round($label['value'] / $regular, 3));

        return [
            'product' => $product,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total' => $favoredPrice !== null ? Money::lineTotal($favoredPrice, $quantity) : round((float) $label['value'], 2),
        ];
    }

    private function validatedDiscount(float $discount, float $subtotal, float $maxPercent): float
    {
        $discount = round(max(0.0, $discount), 2);

        if ($discount === 0.0) {
            return 0.0;
        }

        $max = round($subtotal * $maxPercent / 100, 2);

        if ($discount > $max) {
            $limit = number_format($maxPercent, 0, ',', '.');

            throw ValidationException::withMessages([
                'discount_amount' => $maxPercent > 0
                    ? "Desconto acima do permitido ({$limit}% = R$ ".number_format($max, 2, ',', '.').').'
                    : 'Desconto não está liberado nas configurações do Varejo.',
            ]);
        }

        return $discount;
    }

    /**
     * Aceita o formato novo (lista de pagamentos) e o antigo (uma forma só).
     *
     * @return array<int, array{method: string, amount: float|null}>
     */
    private function normalizeTenders(array $data): array
    {
        $raw = $data['payments'] ?? null;

        if (! $raw && ! empty($data['payment_method'])) {
            $raw = [['method' => $data['payment_method'], 'amount' => $data['payment_method'] === Order::PAYMENT_CASH ? ($data['received_amount'] ?? null) : null]];
        }

        $tenders = [];
        foreach ((array) $raw as $tender) {
            $method = (string) ($tender['method'] ?? '');

            if (! array_key_exists($method, Order::paymentOptions())) {
                throw ValidationException::withMessages(['payments' => 'Forma de pagamento inválida.']);
            }

            $amount = $tender['amount'] ?? null;
            $amount = ($amount === null || $amount === '') ? null : round((float) $amount, 2);

            if ($amount !== null && $amount <= 0) {
                throw ValidationException::withMessages(['payments' => 'Valor de pagamento inválido.']);
            }

            $isCard = in_array($method, [Order::PAYMENT_CREDIT, Order::PAYMENT_DEBIT], true);
            $tenders[] = [
                'method' => $method,
                'amount' => $amount,
                'card_brand' => $isCard ? ($tender['card_brand'] ?? null) : null,
                'nsu' => $isCard ? self::cleanCode($tender['nsu'] ?? null) : null,
                'authorization_code' => $isCard ? self::cleanCode($tender['authorization_code'] ?? null) : null,
                'pix_txid' => $method === Order::PAYMENT_PIX ? self::cleanCode($tender['pix_txid'] ?? null) : null,
            ];
        }

        if ($tenders === []) {
            throw ValidationException::withMessages(['payments' => 'Escolha a forma de pagamento.']);
        }

        if (count($tenders) > 6) {
            throw ValidationException::withMessages(['payments' => 'Máximo de 6 pagamentos por venda.']);
        }

        return $tenders;
    }

    /**
     * Dados de conciliação da forma de pagamento. Duas passadas de cartão
     * na mesma venda ficam juntas: "123, 456".
     */
    private function paymentDetails(array $tenders, string $method): array
    {
        $same = array_filter($tenders, fn ($t) => $t['method'] === $method);
        $join = fn (string $field) => ($values = array_values(array_unique(array_filter(array_column($same, $field))))) ? mb_substr(implode(', ', $values), 0, 120) : null;
        $brands = array_values(array_unique(array_filter(array_column($same, 'card_brand'))));

        return [
            'card_brand' => count($brands) === 1 ? $brands[0] : ($brands ? 'outra' : null),
            'nsu' => $join('nsu'),
            'authorization_code' => $join('authorization_code'),
            'pix_txid' => $join('pix_txid') ? mb_substr($join('pix_txid'), 0, 35) : null,
        ];
    }

    private static function cleanCode(mixed $value): ?string
    {
        $value = trim((string) $value);

        $value = mb_substr((string) preg_replace('/[^A-Za-z0-9\-]/', '', $value), 0, 40);

        return $value === '' ? null : $value;
    }

    /**
     * Distribui o total entre as formas informadas.
     * - Um pagamento sem valor cobre o que faltar.
     * - Só o dinheiro pode passar do total (gera troco).
     *
     * @return array{0: array<string, float>, 1: float|null, 2: float|null} [valor aplicado por forma, recebido em dinheiro, troco]
     */
    private function resolvePayments(array $tenders, float $total): array
    {
        $open = array_values(array_filter($tenders, fn ($t) => $t['amount'] === null));

        if (count($open) > 1) {
            throw ValidationException::withMessages(['payments' => 'Informe o valor de cada forma de pagamento.']);
        }

        $informed = round(array_sum(array_map(fn ($t) => (float) $t['amount'], $tenders)), 2);
        $cashTendered = round(array_sum(array_map(fn ($t) => $t['method'] === Order::PAYMENT_CASH ? (float) $t['amount'] : 0, $tenders)), 2);

        if ($open) {
            $rest = round($total - $informed, 2);

            if ($rest < 0) {
                throw ValidationException::withMessages(['payments' => 'Os pagamentos passam do total da venda.']);
            }

            foreach ($tenders as $i => $t) {
                if ($t['amount'] === null) {
                    $tenders[$i]['amount'] = $rest;
                    if ($t['method'] === Order::PAYMENT_CASH) {
                        $cashTendered = round($cashTendered + $rest, 2);
                    }
                }
            }
            $informed = round($informed + $rest, 2);
        }

        if ($informed + 0.001 < $total) {
            throw ValidationException::withMessages([
                'payments' => 'Falta receber R$ '.number_format($total - $informed, 2, ',', '.').'.',
            ]);
        }

        $change = round($informed - $total, 2);

        if ($change > 0 && $change > $cashTendered + 0.001) {
            throw ValidationException::withMessages(['payments' => 'Só o pagamento em dinheiro pode passar do total (troco).']);
        }

        $applied = [];
        foreach ($tenders as $t) {
            $applied[$t['method']] = round(($applied[$t['method']] ?? 0) + (float) $t['amount'], 2);
        }

        if ($change > 0) {
            $applied[Order::PAYMENT_CASH] = round($applied[Order::PAYMENT_CASH] - $change, 2);
        }

        $applied = array_filter($applied, fn ($amount) => $amount > 0);

        if ($applied === [] && $total > 0) {
            throw ValidationException::withMessages(['payments' => 'Escolha a forma de pagamento.']);
        }

        if ($applied === []) {
            $applied = [$tenders[0]['method'] => 0.0];
        }

        $hasCash = $cashTendered > 0;

        return [$applied, $hasCash ? $cashTendered : null, $hasCash ? $change : null];
    }

    private function mainMethod(array $applied): string
    {
        arsort($applied);

        return (string) array_key_first($applied);
    }

    /**
     * @return array{0: Client|null, 1: string}
     */
    private function resolveFavoredClient(Company $company, array $data): array
    {
        $clientUuid = $data['client'] ?? null;

        if ($clientUuid) {
            $client = Client::where('uuid', $clientUuid)
                ->whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))
                ->first();

            if (! $client) {
                throw ValidationException::withMessages(['client' => 'Cliente não encontrado nesta loja.']);
            }

            return [$client, $client->name];
        }

        $name = trim((string) ($data['client_name'] ?? ''));

        if ($name === '') {
            throw ValidationException::withMessages(['client' => 'Informe o cliente do fiado.']);
        }

        return [null, mb_substr($name, 0, 120)];
    }
}
