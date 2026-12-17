@php
    $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
    $open = $session->isOpen();
    $diff = $summary['difference_amount'];
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>{{ $open ? 'Leitura parcial' : 'Fechamento' }} do caixa</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e4e4e7; font-family: 'Courier New', ui-monospace, monospace; color: #000; }
        .ticket { width: 80mm; margin: 16px auto; background: #fff; padding: 4mm 3mm 6mm; font-size: 11.5px; line-height: 1.35; }
        .center { text-align: center; }
        .bold { font-weight: 700; }
        .small { font-size: 10px; }
        hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .box { border: 1px solid #000; padding: 4px; text-align: center; font-weight: 700; margin: 6px 0; }
        .sign { margin-top: 26px; border-top: 1px solid #000; text-align: center; font-size: 10px; padding-top: 2px; }
        .actions { width: 80mm; margin: 0 auto 16px; display: flex; gap: 8px; font-family: system-ui, sans-serif; }
        .actions button { flex: 1; padding: 10px; border-radius: 8px; border: 0; font-size: 14px; cursor: pointer; background: #4f46e5; color: #fff; }
        .actions button.secondary { background: #27272a; }
@include('retail.partials.paper')
        @media print { body { background: #fff; } .ticket { margin: 0; } .actions { display: none; } }
    </style>
</head>
<body>
    <div class="ticket">
        <div class="center bold">{{ $company->name }}</div>
        <div class="center bold" style="margin-top:4px">{{ $open ? 'LEITURA PARCIAL DO CAIXA' : 'FECHAMENTO DE CAIXA' }}</div>
        @if ($open)
            <div class="center small">Caixa ainda aberto — valores até {{ now()->format('d/m/Y H:i') }}</div>
        @endif
        <hr>
        <div class="row"><span>Operador</span><span>{{ $session->user?->name }}</span></div>
        <div class="row"><span>Abertura</span><span>{{ $session->opened_at?->format('d/m/Y H:i') }}</span></div>
        @unless ($open)
            <div class="row"><span>Fechamento</span><span>{{ $session->closed_at?->format('d/m/Y H:i') }}</span></div>
        @endunless
        <div class="row"><span>Vendas</span><span>{{ $summary['sales_count'] }}</span></div>
        @if ($blind ?? false)
            {{-- Fechamento cego: quem imprime não tem permissão de ver os valores do caixa. --}}
            <hr>
            <div class="bold">DINHEIRO NA GAVETA</div>
            <div class="row"><span>Troco inicial</span><span>{{ $brl($summary['opening_amount']) }}</span></div>
            <div class="row"><span>Suprimentos</span><span>{{ $brl($summary['supplies_amount']) }}</span></div>
            <div class="row"><span>Sangrias</span><span>{{ $brl($summary['withdrawals_amount']) }}</span></div>
            @unless ($open)
                <div class="row bold"><span>Contado</span><span>{{ $brl($summary['counted_cash_amount']) }}</span></div>
            @endunless
            <div class="box">CONFERÊNCIA COM O GERENTE</div>
        @else
        <hr>
        <div class="bold">VENDAS POR FORMA DE PAGAMENTO</div>
        @foreach ($labels as $method => $label)
            @php $value = (float) ($summary['totals_by_payment_method'][$method] ?? 0); @endphp
            @if ($value > 0)
                <div class="row"><span>{{ $label }}</span><span>{{ $brl($value) }}</span></div>
            @endif
        @endforeach
        <div class="row bold"><span>Total vendido</span><span>{{ $brl($summary['sales_total']) }}</span></div>
        <hr>
        <div class="bold">DINHEIRO NA GAVETA</div>
        <div class="row"><span>Troco inicial</span><span>{{ $brl($summary['opening_amount']) }}</span></div>
        <div class="row"><span>+ Vendas em dinheiro</span><span>{{ $brl($summary['totals_by_payment_method']['cash'] ?? 0) }}</span></div>
        <div class="row"><span>+ Suprimentos</span><span>{{ $brl($summary['supplies_amount']) }}</span></div>
        <div class="row"><span>− Sangrias</span><span>{{ $brl($summary['withdrawals_amount']) }}</span></div>
        <div class="row bold"><span>= Esperado</span><span>{{ $brl($summary['expected_cash_amount']) }}</span></div>
        @unless ($open)
            <div class="row"><span>Contado</span><span>{{ $brl($summary['counted_cash_amount']) }}</span></div>
            <div class="box">
                @if (abs((float) $diff) < 0.005)
                    CAIXA CONFERE
                @elseif ($diff > 0)
                    SOBRA DE {{ $brl($diff) }}
                @else
                    FALTA DE {{ $brl(abs($diff)) }}
                @endif
            </div>
        @endunless
        @endif
        @if ($session->movements->isNotEmpty())
            <hr>
            <div class="bold">SANGRIAS E SUPRIMENTOS</div>
            @foreach ($session->movements->sortBy('created_at') as $movement)
                <div class="row small">
                    <span>{{ $movement->created_at->format('H:i') }} {{ $movement->type === \App\Models\CashMovement::TYPE_WITHDRAWAL ? 'Sangria' : 'Suprimento' }}{{ $movement->reason ? ' · '.\Illuminate\Support\Str::limit($movement->reason, 18) : '' }}</span>
                    <span>{{ $brl($movement->amount) }}</span>
                </div>
            @endforeach
        @endif
        @if ($session->closing_notes)
            <hr>
            <div class="small"><b>Observação:</b> {{ $session->closing_notes }}</div>
        @endif
        <div class="sign">Operador</div>
        <div class="sign">Conferido por</div>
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
