@php($paper = $company->retailSettings()->paperWidth())
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Cupom de teste</title>
    <style>
        @page { size: 80mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e4e4e7; font-family: 'Courier New', ui-monospace, monospace; color: #000; }
        .ticket { width: 80mm; margin: 16px auto; background: #fff; padding: 4mm 4mm 10mm; font-size: 12px; line-height: 1.35; }
        .center { text-align: center; }
        .bold { font-weight: 700; }
        .big { font-size: 15px; }
        .muted { font-size: 10px; }
        hr { border: 0; border-top: 1px dashed #000; margin: 6px 0; }
        .edges { border: 2px solid #000; padding: 3px 2px; display: flex; justify-content: space-between; font-weight: 700; }
        .row { display: flex; justify-content: space-between; gap: 6px; }
        .qr { width: 30mm; height: 30mm; margin: 6px auto; }
        .qr svg { width: 100%; height: 100%; }
        .actions { width: 80mm; margin: 0 auto 16px; display: flex; gap: 8px; font-family: system-ui, sans-serif; }
        .actions button { flex: 1; padding: 10px; border-radius: 8px; border: 0; font-size: 14px; cursor: pointer; background: #4f46e5; color: #fff; }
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
        <div class="center bold">CUPOM DE TESTE</div>
        <div class="center muted">Não é documento fiscal · bobina de {{ $paper }} mm</div>
        <div class="center muted">{{ now()->format('d/m/Y H:i:s') }}</div>
        <hr>

        <div class="muted">1. As duas bordas devem sair inteiras:</div>
        <div class="edges"><span>&lt; ESQ</span><span>DIR &gt;</span></div>
        <hr>

        <div class="muted">2. Acentos:</div>
        <div>maçã · pão · feijão · açúcar</div>
        <div>ÁÉÍÓÚ ÂÊÔ ÃÕ Ç àéíóú</div>
        <hr>

        <div class="muted">3. Itens e valores:</div>
        <div>Arroz Tipo 1 Pacote 5kg Marca Exemplo</div>
        <div class="row"><span>2 un x R$ 27,90</span><span>R$ 55,80</span></div>
        <div>Banana Prata</div>
        <div class="row"><span>1,235 kg x R$ 6,99</span><span>R$ 8,63</span></div>
        <hr>
        <div class="row bold big"><span>TOTAL</span><span>R$ 1.234,56</span></div>
        <hr>

        <div class="muted center">4. QR Code (a câmera do celular deve ler):</div>
        <div class="qr">{!! $qrSvg !!}</div>

        <hr>
        <div class="muted center">Se algo saiu cortado, troque a largura da bobina em Varejo › Teste do balcão e imprima de novo.</div>
    </div>

    <div class="actions">
        <button onclick="window.print()">Imprimir de novo</button>
    </div>

    @if (request()->boolean('print'))
        <script>window.addEventListener('load', () => { window.print(); });</script>
    @endif
</body>
</html>
