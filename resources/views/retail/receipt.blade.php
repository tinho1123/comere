@php
    $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
    $address = collect([
        trim(($company->address_street ?? '').', '.($company->address_number ?? ''), ' ,'),
        $company->address_neighborhood,
        trim(($company->address_city ?? '').' - '.($company->address_state ?? ''), ' -'),
    ])->filter()->implode(' · ');
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Cupom #{{ $order->id }}</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e4e4e7; font-family: 'Courier New', ui-monospace, monospace; color: #000; }
        .ticket { width: 80mm; margin: 16px auto; background: #fff; padding: 4mm 4mm 6mm; font-size: 12px; line-height: 1.35; }
        .center { text-align: center; }
        .bold { font-weight: 700; }
        .big { font-size: 15px; }
        .muted { font-size: 10px; }
        hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 1px 0; }
        td.r { text-align: right; white-space: nowrap; }
        .row { display: flex; justify-content: space-between; }
        .notice { border: 1px solid #000; padding: 3px; margin-top: 6px; text-align: center; font-weight: 700; font-size: 11px; }
        .actions { width: 80mm; margin: 0 auto 16px; display: flex; gap: 8px; font-family: system-ui, sans-serif; }
        .actions button { flex: 1; padding: 10px; border-radius: 8px; border: 0; font-size: 14px; cursor: pointer; background: #4f46e5; color: #fff; }
        .actions button.secondary { background: #27272a; }
@include('retail.partials.paper')
        @media print {
            body { background: #fff; }
            .ticket { margin: 0; }
            .actions { display: none; }
        }
    </style>
</head>
<body>
    <div class="ticket">
        <div class="center bold big">{{ $company->name }}</div>
        @if ($address)
            <div class="center muted">{{ $address }}</div>
        @endif
        @if ($settings->get('receipt_header'))
            <div class="center muted">{{ $settings->get('receipt_header') }}</div>
        @endif
        <hr>
        <div class="row"><span>Venda #{{ $order->id }}</span><span>{{ $order->created_at->format('d/m/Y H:i') }}</span></div>
        <hr>
        <table>
            @foreach ($order->items as $item)
                <tr><td colspan="2">{{ $item->product_name }}</td></tr>
                <tr>
                    <td class="muted">{{ \App\Models\Product::quantityLabel($item->quantity, $item->product?->unit_type) }} x {{ $brl($item->unit_price) }}{{ $item->product?->isWeighed() ? '/kg' : '' }}</td>
                    <td class="r">{{ $brl($item->total_amount) }}</td>
                </tr>
            @endforeach
        </table>
        <hr>
        <div class="row"><span>Subtotal</span><span>{{ $brl($order->subtotal) }}</span></div>
        @if ((float) $order->discount_amount > 0)
            <div class="row"><span>Desconto</span><span>- {{ $brl($order->discount_amount) }}</span></div>
        @endif
        @if ((float) $order->fee_amount > 0)
            <div class="row"><span>Acréscimo</span><span>{{ $brl($order->fee_amount) }}</span></div>
        @endif
        <div class="row bold big"><span>TOTAL</span><span>{{ $brl($order->total_amount) }}</span></div>
        <hr>
        @if ($order->payments->count() > 1)
            @foreach ($order->payments as $payment)
                <div class="row"><span>{{ \App\Models\Order::paymentOptions()[$payment->method] ?? $payment->method }}</span><span>{{ $brl($payment->amount) }}</span></div>
            @endforeach
        @else
            <div class="row"><span>Pagamento</span><span>{{ $paymentLabel }}</span></div>
        @endif
        @if ($order->received_amount !== null)
            <div class="row"><span>Recebido em dinheiro</span><span>{{ $brl($order->received_amount) }}</span></div>
            <div class="row bold"><span>Troco</span><span>{{ $brl($order->change_amount) }}</span></div>
        @endif
        @if ($order->payment_method === 'favored')
            <div class="row"><span>Cliente</span><span>{{ $order->client?->name ?? $favoredClientName ?? '' }}</span></div>
            <div class="muted" style="margin-top:10px">Assinatura: ______________________________</div>
        @endif
        <div class="notice">NÃO É DOCUMENTO FISCAL</div>
        @if ($settings->get('receipt_footer'))
            <div class="center" style="margin-top:6px">{{ $settings->get('receipt_footer') }}</div>
        @endif
    </div>
    <div class="actions">
        <button onclick="window.print()">Imprimir</button>
        <button class="secondary" onclick="window.close()">Fechar</button>
    </div>
    @if (request()->boolean('print'))
        <script>window.addEventListener('load', () => { window.print(); });</script>
    @endif
</body>
</html>
