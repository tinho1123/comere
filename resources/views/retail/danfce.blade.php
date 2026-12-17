@php
    $brl = fn ($v) => number_format((float) $v, 2, ',', '.');
    $fmtDoc = fn ($d) => \App\Models\CompanyFiscalSetting::formatCnpj($d);
    $homolog = $document->environment == \App\Models\CompanyFiscalSetting::ENV_HOMOLOGATION;
    $contingency = (bool) $document->contingency;
    $address = collect([
        trim(($settings->street ?? '').', '.($settings->number ?? ''), ' ,'),
        $settings->district,
        trim(($settings->city ?? '').' - '.($settings->state ?? ''), ' -'),
    ])->filter()->implode(', ');
    $key = trim(chunk_split((string) $document->access_key, 4, ' '));
    $payLabels = \App\Models\Order::paymentOptions() + ['favored' => 'Fiado'];
    // O troco sai do dinheiro: o valor pago em dinheiro é o aplicado + o troco (como no XML).
    $change = (float) ($order->change_amount ?? 0);
    $paid = ($order->payments->isNotEmpty()
        ? $order->payments->map(fn ($p) => ['method' => $p->method, 'label' => $payLabels[$p->method] ?? $p->method, 'amount' => (float) $p->amount])
        : collect([['method' => $order->payment_method, 'label' => $payLabels[$order->payment_method] ?? $order->payment_method, 'amount' => (float) $order->total_amount]]))
        ->values();
    if ($change > 0 && ($i = $paid->search(fn ($p) => $p['method'] === 'cash')) !== false) {
        $paid = $paid->replace([$i => array_merge($paid[$i], ['amount' => $paid[$i]['amount'] + $change])]);
    }
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>NFC-e {{ $document->number }}</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e4e4e7; font-family: 'Courier New', ui-monospace, monospace; color: #000; }
        .ticket { width: 80mm; margin: 16px auto; background: #fff; padding: 4mm 3mm 6mm; font-size: 11px; line-height: 1.3; }
        .center { text-align: center; }
        .bold { font-weight: 700; }
        .small { font-size: 9.5px; }
        hr { border: 0; border-top: 1px dashed #000; margin: 5px 0; }
        table { width: 100%; border-collapse: collapse; }
        th { font-size: 9.5px; text-align: left; border-bottom: 1px solid #000; }
        td { vertical-align: top; padding: 1px 0; font-size: 10px; }
        .r { text-align: right; white-space: nowrap; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .box { border: 1px solid #000; padding: 3px; text-align: center; font-weight: 700; margin: 5px 0; }
        .qr { width: 34mm; height: 34mm; margin: 4px auto; }
        .qr svg { width: 100%; height: 100%; }
        .key { word-spacing: 2px; font-size: 10px; }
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
        <div class="center bold">{{ $settings->trade_name ?: $settings->legal_name }}</div>
        <div class="center small">{{ $settings->legal_name }}</div>
        <div class="center small">CNPJ {{ $fmtDoc($settings->cnpj) }} · IE {{ $settings->state_registration }}</div>
        @if ($address)
            <div class="center small">{{ $address }}</div>
        @endif
        <hr>
        <div class="center bold small">Documento Auxiliar da Nota Fiscal de Consumidor Eletrônica</div>
        @if ($homolog)
            <div class="box">EMITIDA EM AMBIENTE DE HOMOLOGAÇÃO — SEM VALOR FISCAL</div>
        @endif
        @if ($contingency)
            <div class="box">EMITIDA EM CONTINGÊNCIA<br><span class="small">Pendente de autorização</span></div>
        @endif
        <hr>
        <table>
            <thead>
                <tr><th>Cód</th><th>Descrição</th><th class="r">Qtd</th><th class="r">Unit</th><th class="r">Total</th></tr>
            </thead>
            <tbody>
                @foreach ($order->items as $item)
                    <tr>
                        <td>{{ $loop->iteration }}</td>
                        <td>{{ \Illuminate\Support\Str::limit($item->product_name, 22, '') }}</td>
                        <td class="r">{{ $item->product?->isWeighed() ? number_format((float) $item->quantity, 3, ',', '.').' KG' : ((int) $item->quantity).' UN' }}</td>
                        <td class="r">{{ $brl($item->unit_price) }}</td>
                        <td class="r">{{ $brl($item->total_amount) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <hr>
        <div class="row"><span>Qtd. total de itens</span><span>{{ $order->items->count() }}</span></div>
        <div class="row"><span>Valor total R$</span><span>{{ $brl($order->subtotal) }}</span></div>
        @if ((float) $order->discount_amount > 0)
            <div class="row"><span>Desconto R$</span><span>{{ $brl($order->discount_amount) }}</span></div>
        @endif
        @if ((float) $order->fee_amount > 0)
            <div class="row"><span>Acréscimo R$</span><span>{{ $brl($order->fee_amount) }}</span></div>
        @endif
        <div class="row bold"><span>Valor a pagar R$</span><span>{{ $brl($order->total_amount) }}</span></div>
        <div class="row small" style="margin-top:3px"><span>FORMA PAGAMENTO</span><span>VALOR PAGO R$</span></div>
        @foreach ($paid as $p)
            <div class="row"><span>{{ $p['label'] }}</span><span>{{ $brl($p['amount']) }}</span></div>
        @endforeach
        @if ($order->change_amount !== null && (float) $order->change_amount > 0)
            <div class="row"><span>Troco R$</span><span>{{ $brl($order->change_amount) }}</span></div>
        @endif
        <hr>
        <div class="center small">Consulte pela chave de acesso em</div>
        <div class="center small">{{ $document->consult_url }}</div>
        <div class="center key bold">{{ $key }}</div>
        <hr>
        <div class="center small">
            @if ($cpf)
                CONSUMIDOR CPF: {{ substr($cpf, 0, 3).'.'.substr($cpf, 3, 3).'.'.substr($cpf, 6, 3).'-'.substr($cpf, 9) }}
            @else
                CONSUMIDOR NÃO IDENTIFICADO
            @endif
        </div>
        <hr>
        <div class="center small bold">
            NFC-e nº {{ str_pad($document->number, 9, '0', STR_PAD_LEFT) }} · Série {{ str_pad($document->series, 3, '0', STR_PAD_LEFT) }} · {{ $document->issued_at?->format('d/m/Y H:i:s') }}
        </div>
        @if ($document->protocol)
            <div class="center small">Protocolo de autorização: {{ $document->protocol }}</div>
            <div class="center small">Data de autorização: {{ $document->authorized_at?->format('d/m/Y H:i:s') }}</div>
        @endif
        @if ($qrSvg)
            <div class="qr">{!! $qrSvg !!}</div>
        @endif
        <div class="center small">Tributos: conforme Lei 12.741/2012, consulte o estabelecimento.</div>
        @if ($document->status === \App\Models\FiscalDocument::STATUS_CANCELLED)
            <div class="box">NFC-e CANCELADA</div>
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
