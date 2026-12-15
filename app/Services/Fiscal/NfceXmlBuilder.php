<?php

namespace App\Services\Fiscal;

use App\Models\CompanyFiscalSetting;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Rules\Barcode;
use App\Support\Money;
use Carbon\CarbonInterface;
use NFePHP\NFe\Make;
use stdClass;

/**
 * Monta o XML (ainda sem assinatura) da NFC-e de uma venda do PDV.
 *
 * Regras de tributação: cada produto usa o CFOP/CSOSN/CST do próprio
 * cadastro e, na falta, o padrão da loja. Valide os padrões com o contador.
 */
class NfceXmlBuilder
{
    /** Código IBGE da UF (cUF). */
    public const UF_CODES = [
        'RO' => 11, 'AC' => 12, 'AM' => 13, 'RR' => 14, 'PA' => 15, 'AP' => 16, 'TO' => 17, 'MA' => 21,
        'PI' => 22, 'CE' => 23, 'RN' => 24, 'PB' => 25, 'PE' => 26, 'AL' => 27, 'SE' => 28, 'BA' => 29,
        'MG' => 31, 'ES' => 32, 'RJ' => 33, 'SP' => 35, 'PR' => 41, 'SC' => 42, 'RS' => 43, 'MS' => 50,
        'MT' => 51, 'GO' => 52, 'DF' => 53,
    ];

    /** Forma de pagamento do Comere → tPag da NF-e. */
    public const PAYMENT_CODES = [
        Order::PAYMENT_CASH => '01',
        Order::PAYMENT_CREDIT => '03',
        Order::PAYMENT_DEBIT => '04',
        'favored' => '05', // crédito loja (fiado)
        Order::PAYMENT_PIX => '17',
    ];

    public const CONTINGENCY_REASON = 'Falha de comunicação com a SEFAZ no momento da venda';

    /**
     * @param  array<int, array{method: string, amount: float}>  $payments  formas e valores aplicados
     */
    public function build(
        CompanyFiscalSetting $settings,
        Order $order,
        array $payments,
        int $series,
        int $number,
        CarbonInterface $issuedAt,
        bool $contingency = false,
        ?string $cpf = null,
    ): string {
        $make = new Make;
        $uf = strtoupper((string) $settings->state);
        $env = (int) $settings->environment;

        $std = new stdClass;
        $std->versao = '4.00';
        $std->Id = null;
        $make->taginfNFe($std);

        $std = new stdClass;
        $std->cUF = self::UF_CODES[$uf] ?? 33;
        $std->cNF = str_pad((string) random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $std->natOp = 'VENDA AO CONSUMIDOR';
        $std->mod = 65;
        $std->serie = $series;
        $std->nNF = $number;
        $std->dhEmi = $issuedAt->format('Y-m-d\TH:i:sP');
        $std->dhSaiEnt = null;
        $std->tpNF = 1;
        $std->idDest = 1;
        $std->cMunFG = $settings->city_ibge_code;
        $std->tpImp = 4; // DANFE NFC-e
        $std->tpEmis = $contingency ? 9 : 1;
        $std->cDV = 0;
        $std->tpAmb = $env;
        $std->finNFe = 1;
        $std->indFinal = 1;
        $std->indPres = 1; // presencial
        $std->procEmi = 0;
        $std->verProc = 'Comere 1.0';
        $std->dhCont = $contingency ? $issuedAt->format('Y-m-d\TH:i:sP') : null;
        $std->xJust = $contingency ? self::CONTINGENCY_REASON : null;
        $make->tagide($std);

        $std = new stdClass;
        $std->xNome = $env === CompanyFiscalSetting::ENV_HOMOLOGATION
            ? 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL'
            : mb_substr($settings->legal_name, 0, 60);
        $std->xFant = $settings->trade_name ? mb_substr($settings->trade_name, 0, 60) : null;
        $std->IE = preg_replace('/\D/', '', (string) $settings->state_registration);
        $std->CRT = $settings->tax_regime;
        $std->CNPJ = preg_replace('/\D/', '', (string) $settings->cnpj);
        $make->tagemit($std);

        $std = new stdClass;
        $std->xLgr = mb_substr($settings->street, 0, 60);
        $std->nro = mb_substr($settings->number, 0, 60);
        $std->xCpl = $settings->complement ? mb_substr($settings->complement, 0, 60) : null;
        $std->xBairro = mb_substr($settings->district, 0, 60);
        $std->cMun = $settings->city_ibge_code;
        $std->xMun = mb_substr($settings->city, 0, 60);
        $std->UF = $uf;
        $std->CEP = preg_replace('/\D/', '', (string) $settings->zip);
        $std->cPais = 1058;
        $std->xPais = 'Brasil';
        $std->fone = $settings->phone ? preg_replace('/\D/', '', $settings->phone) : null;
        $make->tagenderEmit($std);

        if ($cpf) {
            $std = new stdClass;
            $std->CPF = $cpf;
            $std->indIEDest = 9;
            $make->tagdest($std);
        }

        $items = $order->items()->with('product')->get();
        $subtotal = max(0.01, (float) $order->subtotal);
        $discountLeft = round((float) $order->discount_amount, 2);
        $surchargeLeft = round((float) $order->fee_amount, 2);
        $count = $items->count();

        foreach ($items->values() as $i => $item) {
            $n = $i + 1;
            /** @var Product|null $product */
            $product = $item->product;
            $lineTotal = round((float) $item->total_amount, 2);
            $isLast = $n === $count;

            // Desconto e acréscimo da venda rateados pelos itens (o último
            // fica com a sobra do arredondamento).
            $discount = $isLast ? $discountLeft : round((float) $order->discount_amount * $lineTotal / $subtotal, 2);
            $surcharge = $isLast ? $surchargeLeft : round((float) $order->fee_amount * $lineTotal / $subtotal, 2);
            $discountLeft = round($discountLeft - $discount, 2);
            $surchargeLeft = round($surchargeLeft - $surcharge, 2);

            $ean = $product?->barcode && Barcode::looksLikeGtin($product->barcode) && Barcode::hasValidCheckDigit($product->barcode)
                ? $product->barcode : 'SEM GTIN';

            $std = new stdClass;
            $std->item = $n;
            $std->cProd = (string) ($product?->id ?? $item->product_id ?? $n);
            $std->cEAN = $ean;
            $std->xProd = $env === CompanyFiscalSetting::ENV_HOMOLOGATION && $n === 1
                ? 'NOTA FISCAL EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL'
                : mb_substr($item->product_name, 0, 120);
            $std->NCM = $product?->ncm;
            $std->CEST = $product?->cest ?: null;
            $std->CFOP = $product?->cfop ?: $settings->default_cfop;
            // Produto por peso: KG com 3 casas. Na etiqueta com preço, o total
            // é o da etiqueta; o valor unitário sai dele (até 10 casas) para
            // quantidade × unitário bater com o total, como a SEFAZ confere.
            $unit = $product?->isWeighed() ? 'KG' : 'UN';
            $quantity = round((float) $item->quantity, 3);
            $unitPrice = (float) $item->unit_price;
            $unitPriceText = abs(Money::lineTotal($unitPrice, $quantity) - $lineTotal) < 0.005
                ? number_format($unitPrice, 2, '.', '')
                : rtrim(rtrim(number_format($lineTotal / $quantity, 10, '.', ''), '0'), '.');
            $quantityText = $unit === 'KG' ? number_format($quantity, 3, '.', '') : (string) (int) round($quantity);

            $std->uCom = $unit;
            $std->qCom = $quantityText;
            $std->vUnCom = $unitPriceText;
            $std->vProd = number_format($lineTotal, 2, '.', '');
            $std->cEANTrib = $ean;
            $std->uTrib = $unit;
            $std->qTrib = $quantityText;
            $std->vUnTrib = $unitPriceText;
            $std->vDesc = $discount > 0 ? number_format($discount, 2, '.', '') : null;
            $std->vOutro = $surcharge > 0 ? number_format($surcharge, 2, '.', '') : null;
            $std->indTot = 1;
            $make->tagprod($std);

            if ($std->CEST) {
                $cest = new stdClass;
                $cest->item = $n;
                $cest->CEST = $std->CEST;
                $make->tagCEST($cest);
            }

            $std = new stdClass;
            $std->item = $n;
            $make->tagimposto($std);

            $base = round($lineTotal - $discount + $surcharge, 2);
            $this->icms($make, $settings, $product, $n, $base);
            $this->pisCofins($make, $n);
        }

        $make->tagICMSTot(new stdClass);

        $std = new stdClass;
        $std->modFrete = 9; // sem frete
        $make->tagtransp($std);

        $change = round((float) ($order->change_amount ?? 0), 2);
        $std = new stdClass;
        $std->vTroco = $change > 0 ? number_format($change, 2, '.', '') : null;
        $make->tagpag($std);

        foreach ($payments as $payment) {
            $tPag = self::PAYMENT_CODES[$payment['method']] ?? '99';
            $amount = (float) $payment['amount'];

            // No dinheiro, vPag é o valor entregue pelo cliente (o troco vai em vTroco).
            if ($payment['method'] === Order::PAYMENT_CASH && $change > 0) {
                $amount += $change;
            }

            $std = new stdClass;
            $std->indPag = 0;
            $std->tPag = $tPag;
            $std->vPag = number_format($amount, 2, '.', '');
            if (in_array($tPag, ['03', '04', '17'], true)) {
                $std->tpIntegra = 2; // maquininha/Pix não integrados ao sistema
            }
            // Cartão: bandeira e autorização, quando o caixa informou (opcionais com tpIntegra 2).
            if (in_array($tPag, ['03', '04'], true)) {
                if ($band = OrderPayment::CARD_BRANDS[$payment['card_brand'] ?? '']['tband'] ?? null) {
                    $std->tBand = $band;
                }
                if (! empty($payment['authorization_code']) && ! str_contains($payment['authorization_code'], ',')) {
                    $std->cAut = mb_substr($payment['authorization_code'], 0, 20);
                }
            }
            if ($tPag === '99') {
                $std->xPag = 'Outros';
            }
            $make->tagdetPag($std);
        }

        $info = new stdClass;
        $info->infCpl = 'Venda #'.$order->id.($contingency ? ' - EMITIDA EM CONTINGENCIA' : '');
        $make->taginfAdic($info);

        $resp = config('services.nfce.responsible');
        if (! empty($resp['cnpj'])) {
            $std = new stdClass;
            $std->CNPJ = $resp['cnpj'];
            $std->xContato = $resp['contact'];
            $std->email = $resp['email'];
            $std->fone = $resp['phone'];
            $make->taginfRespTec($std);
        }

        return $make->getXML();
    }

    private function icms(Make $make, CompanyFiscalSetting $settings, ?Product $product, int $n, float $base): void
    {
        $std = new stdClass;
        $std->item = $n;
        $std->orig = (int) ($product?->origin ?? 0);

        if ($settings->isSimples()) {
            $std->CSOSN = $product?->tax_code ?: $settings->default_csosn;
            $make->tagICMSSN($std);

            return;
        }

        $cst = $product?->tax_code ?: $settings->default_cst;
        $std->CST = $cst;

        if (in_array($cst, ['00', '20'], true)) {
            $rate = (float) ($product?->icms_rate ?? $settings->default_icms_rate);
            $std->modBC = 3;
            $std->vBC = number_format($base, 2, '.', '');
            $std->pICMS = number_format($rate, 2, '.', '');
            $std->vICMS = number_format(round($base * $rate / 100, 2), 2, '.', '');
            if ($cst === '20') {
                $std->pRedBC = '0.00';
            }
        }

        $make->tagICMS($std);
    }

    private function pisCofins(Make $make, int $n): void
    {
        // Sem destaque de PIS/COFINS na NFC-e (CST 99 com valores zerados),
        // como no exemplo oficial do NFePHP. Ajuste com o contador se preciso.
        $std = new stdClass;
        $std->item = $n;
        $std->CST = '99';
        $std->vBC = '0.00';
        $std->pPIS = '0.0000';
        $std->vPIS = '0.00';
        $make->tagPIS($std);

        $std = new stdClass;
        $std->item = $n;
        $std->CST = '99';
        $std->vBC = '0.00';
        $std->pCOFINS = '0.0000';
        $std->vCOFINS = '0.00';
        $make->tagCOFINS($std);
    }
}
