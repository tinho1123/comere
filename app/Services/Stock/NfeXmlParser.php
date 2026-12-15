<?php

namespace App\Services\Stock;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;

/**
 * Lê o XML de uma NF-e (modelo 55) — o arquivo que o fornecedor manda por
 * e-mail junto com o DANFE — e devolve só o que interessa para dar entrada
 * no estoque.
 *
 * Aceita o XML autorizado (<nfeProc>) ou só a nota (<NFe>).
 */
class NfeXmlParser
{
    private const NS = 'http://www.portalfiscal.inf.br/nfe';

    /**
     * @return array{
     *     access_key: string, number: string, series: ?string, issued_at: ?string, model: string,
     *     issuer_document: string, issuer_name: string, recipient_document: ?string,
     *     products_amount: float, total_amount: float,
     *     items: array<int, array<string, mixed>>
     * }
     */
    public function parse(string $xml): array
    {
        $xml = trim(preg_replace('/^\xEF\xBB\xBF/', '', $xml));

        if ($xml === '' || ! str_starts_with(ltrim($xml), '<')) {
            throw $this->invalid('O arquivo não é um XML.');
        }

        // O XML vem de fora: recusa DTD (entidades) e não acessa a rede.
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw $this->invalid('XML inválido.');
        }

        $previous = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($doc === false) {
            throw $this->invalid('Não foi possível ler o XML. Confira se é o arquivo .xml da nota (não o PDF do DANFE).');
        }

        $doc->registerXPathNamespace('n', self::NS);
        $inf = $this->first($doc, '//n:infNFe');

        if (! $inf) {
            throw $this->invalid('Este XML não é de uma NF-e.');
        }

        $inf->registerXPathNamespace('n', self::NS);
        $ide = $this->first($inf, 'n:ide');
        $model = $this->text($ide, 'n:mod');

        if ($model !== '55') {
            throw $this->invalid($model === '65'
                ? 'Este XML é de uma NFC-e (cupom de consumidor). Para entrada de mercadoria, use a NF-e do fornecedor.'
                : 'Modelo de nota não suportado.');
        }

        $key = $this->text($doc, '//n:protNFe/n:infProt/n:chNFe')
            ?: preg_replace('/\D/', '', (string) ($inf['Id'] ?? ''));

        if (! preg_match('/^\d{44}$/', (string) $key)) {
            throw $this->invalid('Chave de acesso da nota não encontrada.');
        }

        $issuerDocument = $this->text($inf, 'n:emit/n:CNPJ') ?: $this->text($inf, 'n:emit/n:CPF');

        $items = [];
        foreach ($inf->xpath('n:det') ?: [] as $det) {
            $det->registerXPathNamespace('n', self::NS);
            $items[] = $this->item($det);
        }

        if ($items === []) {
            throw $this->invalid('A nota não tem itens.');
        }

        return [
            'access_key' => $key,
            'number' => $this->text($ide, 'n:nNF') ?? '',
            'series' => $this->text($ide, 'n:serie'),
            'issued_at' => $this->text($ide, 'n:dhEmi') ?? $this->text($ide, 'n:dEmi'),
            'model' => $model,
            'issuer_document' => (string) $issuerDocument,
            'issuer_name' => $this->text($inf, 'n:emit/n:xFant') ?: ($this->text($inf, 'n:emit/n:xNome') ?? 'Fornecedor'),
            'recipient_document' => $this->text($inf, 'n:dest/n:CNPJ') ?: $this->text($inf, 'n:dest/n:CPF'),
            'products_amount' => $this->number($inf, 'n:total/n:ICMSTot/n:vProd'),
            'total_amount' => $this->number($inf, 'n:total/n:ICMSTot/n:vNF'),
            'items' => $items,
        ];
    }

    private function item(SimpleXMLElement $det): array
    {
        $p = 'n:prod/';

        // Custo real do item: valor dos produtos − desconto + despesas
        // acessórias + IPI + ICMS-ST (o que o mercado efetivamente paga).
        $cost = $this->number($det, $p.'n:vProd')
            - $this->number($det, $p.'n:vDesc')
            + $this->number($det, $p.'n:vFrete')
            + $this->number($det, $p.'n:vSeg')
            + $this->number($det, $p.'n:vOutro')
            + $this->number($det, 'n:imposto/n:IPI/n:IPITrib/n:vIPI')
            + $this->sum($det, 'n:imposto/n:ICMS/*/n:vICMSST')
            + $this->sum($det, 'n:imposto/n:ICMS/*/n:vFCPST');

        $quantity = $this->number($det, $p.'n:qCom');
        $taxQuantity = $this->number($det, $p.'n:qTrib');

        return [
            'item_number' => (int) ($det['nItem'] ?? 0),
            'supplier_code' => $this->text($det, $p.'n:cProd'),
            'ean' => $this->gtin($this->text($det, $p.'n:cEAN')),
            'ean_unit' => $this->gtin($this->text($det, $p.'n:cEANTrib')),
            'description' => mb_substr((string) $this->text($det, $p.'n:xProd'), 0, 255),
            'ncm' => $this->text($det, $p.'n:NCM'),
            'cfop' => $this->text($det, $p.'n:CFOP'),
            'unit' => mb_substr((string) $this->text($det, $p.'n:uCom'), 0, 6),
            'tax_unit' => $this->text($det, $p.'n:uTrib'),
            'quantity' => $quantity,
            'tax_quantity' => $taxQuantity,
            'unit_price' => $this->number($det, $p.'n:vUnCom'),
            'total_cost' => round(max(0, $cost), 2),
            // Rastreabilidade (grupo <rastro>): lote e validade, quando o fornecedor informa.
            'batch_code' => ($lot = $this->text($det, $p.'n:rastro/n:nLote')) ? mb_substr($lot, 0, 40) : null,
            'expires_at' => $this->date($this->text($det, $p.'n:rastro/n:dVal')),
        ];
    }

    private function date(?string $value): ?string
    {
        return $value && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }

    /** "SEM GTIN" e vazio viram null. */
    private function gtin(?string $value): ?string
    {
        $value = preg_replace('/\D/', '', (string) $value);

        return $value === '' ? null : $value;
    }

    private function first(SimpleXMLElement $node, string $path): ?SimpleXMLElement
    {
        $node->registerXPathNamespace('n', self::NS);
        $found = $node->xpath($path);

        return $found ? $found[0] : null;
    }

    private function text(?SimpleXMLElement $node, string $path): ?string
    {
        if (! $node) {
            return null;
        }

        $found = $this->first($node, $path);
        $value = $found !== null ? trim((string) $found) : '';

        return $value === '' ? null : $value;
    }

    private function number(?SimpleXMLElement $node, string $path): float
    {
        return (float) ($this->text($node, $path) ?? 0);
    }

    private function sum(SimpleXMLElement $node, string $path): float
    {
        $node->registerXPathNamespace('n', self::NS);

        return array_sum(array_map(fn ($v) => (float) $v, $node->xpath($path) ?: []));
    }

    private function invalid(string $message): ValidationException
    {
        return ValidationException::withMessages(['xml' => $message]);
    }
}
