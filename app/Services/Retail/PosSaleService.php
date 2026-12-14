<?php

namespace App\Services\Retail;

use App\Models\Client;
use App\Models\Company;
use App\Models\FavoredTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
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

    public function __construct(private CashRegisterService $registers) {}

    /**
     * @param  array{items: array<int, array{product: string, quantity: int}>, payment_method: string, discount_amount?: float|null, received_amount?: float|null, client?: string|null, client_name?: string|null}  $data
     */
    public function sell(Company $company, User $user, array $data): Order
    {
        $settings = $company->retailSettings();
        $paymentMethod = $data['payment_method'] ?? null;

        if (! array_key_exists($paymentMethod, Order::paymentOptions())) {
            throw ValidationException::withMessages(['payment_method' => 'Escolha a forma de pagamento.']);
        }

        $register = $this->registers->currentFor($company, $user);

        if (! $register && $settings->bool('require_open_register')) {
            throw ValidationException::withMessages(['register' => 'Abra o caixa antes de vender.']);
        }

        $isFavored = $paymentMethod === self::PAYMENT_FAVORED;
        $client = null;
        $clientName = null;

        if ($isFavored) {
            if (! $settings->bool('allow_favored')) {
                throw ValidationException::withMessages(['payment_method' => 'Venda fiado está desativada nas configurações do Varejo.']);
            }

            [$client, $clientName] = $this->resolveFavoredClient($company, $data);
        }

        $quantities = $this->mergeQuantities($data['items'] ?? []);

        return DB::transaction(function () use ($company, $user, $data, $settings, $paymentMethod, $register, $isFavored, $client, $clientName, $quantities) {
            $products = Product::where('company_id', $company->id)
                ->whereIn('uuid', array_keys($quantities))
                ->lockForUpdate()
                ->get()
                ->keyBy('uuid');

            $lines = [];
            foreach ($quantities as $uuid => $quantity) {
                $product = $products->get($uuid);

                if (! $product || ! $product->active) {
                    throw ValidationException::withMessages(['items' => 'Um dos produtos não está mais disponível. Remova e bipe de novo.']);
                }

                if ($settings->bool('block_without_stock') && ! $product->hasSufficientStock($quantity)) {
                    throw ValidationException::withMessages([
                        'items' => "Estoque insuficiente para \"{$product->name}\". Disponível: {$product->quantity}.",
                    ]);
                }

                $unitPrice = ($isFavored && (float) $product->favored_price > 0)
                    ? (float) $product->favored_price
                    : $product->salePrice();

                $lines[] = [
                    'product' => $product,
                    'quantity' => $quantity,
                    'unit_price' => round($unitPrice, 2),
                    'total' => round($unitPrice * $quantity, 2),
                ];
            }

            $subtotal = round(array_sum(array_column($lines, 'total')), 2);
            $discount = $this->validatedDiscount((float) ($data['discount_amount'] ?? 0), $subtotal, $settings->maxDiscountPercent());
            $surcharge = $isFavored ? 0.0 : round(array_sum(array_map(
                fn ($line) => $line['product']->getSurchargeFor($paymentMethod, $line['total'], $line['quantity']),
                $lines
            )), 2);
            $total = round($subtotal - $discount + $surcharge, 2);

            [$received, $change] = $this->resolvePayment($paymentMethod, $total, $data['received_amount'] ?? null);

            $order = Order::create([
                'uuid' => (string) Str::uuid(),
                'company_id' => $company->id,
                'cash_register_session_id' => $register?->id,
                'client_id' => $client?->id,
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
                'fee_amount' => $surcharge,
                'total_amount' => $total,
                'received_amount' => $received,
                'change_amount' => $change,
                'status' => Order::STATUS_DELIVERED,
                'channel' => Order::CHANNEL_PRESENTIAL,
                'payment_method' => $paymentMethod,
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

                OrderItem::create([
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

            return $order->load('items');
        });
    }

    /**
     * @return array<string, int> uuid do produto => quantidade somada
     */
    private function mergeQuantities(array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $uuid = (string) ($item['product'] ?? '');
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($uuid === '' || $quantity < 1) {
                continue;
            }

            $quantities[$uuid] = ($quantities[$uuid] ?? 0) + $quantity;
        }

        if ($quantities === []) {
            throw ValidationException::withMessages(['items' => 'Bipe pelo menos um produto.']);
        }

        return $quantities;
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
     * @return array{0: float|null, 1: float|null} [recebido, troco]
     */
    private function resolvePayment(string $paymentMethod, float $total, mixed $received): array
    {
        if ($paymentMethod !== Order::PAYMENT_CASH) {
            return [null, null];
        }

        $received = $received === null || $received === '' ? $total : round((float) $received, 2);

        if ($received + 0.001 < $total) {
            throw ValidationException::withMessages([
                'received_amount' => 'Valor recebido menor que o total da venda.',
            ]);
        }

        return [$received, round($received - $total, 2)];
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
