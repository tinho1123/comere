<?php

namespace App\Services\Retail;

use App\Models\CashRegisterSession;
use App\Models\Company;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashRegisterService
{
    public function currentFor(Company $company, User $user): ?CashRegisterSession
    {
        return CashRegisterSession::where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->open()
            ->latest('id')
            ->first();
    }

    public function open(Company $company, User $user, float $openingAmount): CashRegisterSession
    {
        if ($openingAmount < 0) {
            throw ValidationException::withMessages(['opening_amount' => 'O troco inicial não pode ser negativo.']);
        }

        return DB::transaction(function () use ($company, $user, $openingAmount) {
            // Um operador só tem um caixa aberto por vez.
            if ($this->currentFor($company, $user)) {
                throw ValidationException::withMessages(['register' => 'Você já tem um caixa aberto.']);
            }

            return CashRegisterSession::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'status' => CashRegisterSession::STATUS_OPEN,
                'opening_amount' => round($openingAmount, 2),
                'opened_at' => now(),
            ]);
        });
    }

    /**
     * Totais do caixa até agora, por forma de pagamento.
     * Dinheiro esperado na gaveta = troco inicial + vendas em dinheiro.
     */
    public function summary(CashRegisterSession $session): array
    {
        $orderIds = Order::where('company_id', $session->company_id)
            ->where('cash_register_session_id', $session->id)
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->pluck('id');

        // Valor aplicado por forma (no dinheiro já sem o troco). Vendas
        // pagas em mais de uma forma entram em cada uma pelo seu valor.
        $rows = OrderPayment::where('company_id', $session->company_id)
            ->whereIn('order_id', $orderIds)
            ->selectRaw('method, SUM(amount) as total')
            ->groupBy('method')
            ->pluck('total', 'method');

        $totals = [];
        foreach (array_keys(Order::paymentOptions()) as $method) {
            $totals[$method] = round((float) ($rows[$method] ?? 0), 2);
        }

        $opening = (float) $session->opening_amount;

        return [
            'opening_amount' => $opening,
            'totals_by_payment_method' => $totals,
            'sales_total' => round(array_sum($totals), 2),
            'sales_count' => $orderIds->count(),
            'expected_cash_amount' => round($opening + $totals[Order::PAYMENT_CASH], 2),
        ];
    }

    public function close(CashRegisterSession $session, float $countedCash, ?string $notes = null): CashRegisterSession
    {
        if (! $session->isOpen()) {
            throw ValidationException::withMessages(['register' => 'Este caixa já foi fechado.']);
        }

        if ($countedCash < 0) {
            throw ValidationException::withMessages(['counted_cash_amount' => 'O valor contado não pode ser negativo.']);
        }

        $summary = $this->summary($session);

        $session->update([
            'status' => CashRegisterSession::STATUS_CLOSED,
            'expected_cash_amount' => $summary['expected_cash_amount'],
            'counted_cash_amount' => round($countedCash, 2),
            'difference_amount' => round($countedCash - $summary['expected_cash_amount'], 2),
            'totals_by_payment_method' => $summary['totals_by_payment_method'],
            'sales_count' => $summary['sales_count'],
            'closing_notes' => $notes,
            'closed_at' => now(),
        ]);

        return $session->refresh();
    }
}
