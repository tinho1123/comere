<?php

namespace Tests\Support;

use NFePHP\Common\Soap\SoapBase;
use NFePHP\Common\Soap\SoapInterface;
use RuntimeException;

/**
 * SEFAZ simulada para testes: responde autorização, cancelamento, status e
 * consulta pela chave no mesmo formato da SEFAZ real. Nada sai da máquina.
 */
class FakeSefaz extends SoapBase implements SoapInterface
{
    /** authorize | reject | offline */
    public string $mode = 'authorize';

    public string $rejectCode = '778';

    public string $rejectMessage = 'Rejeicao: Informado NCM inexistente';

    public string $cancelCode = '135';

    /** @var array<int, string> requisições recebidas (corpo) */
    public array $requests = [];

    private int $protocol = 333260000000000;

    public function send(
        $url,
        $operation = '',
        $action = '',
        $soapver = SOAP_1_2,
        $parameters = [],
        $namespaces = [],
        $request = '',
        $soapheader = null
    ) {
        $this->requests[] = $request;

        if ($this->mode === 'offline') {
            throw new RuntimeException('cURL error 28: Connection timed out');
        }

        $now = now()->format('Y-m-d\TH:i:sP');
        $ns = 'xmlns="http://www.portalfiscal.inf.br/nfe"';

        if (str_contains($request, '<consStatServ')) {
            return "<retConsStatServ {$ns} versao=\"4.00\"><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><cStat>107</cStat><xMotivo>Servico em Operacao</xMotivo><cUF>33</cUF><dhRecbto>{$now}</dhRecbto><tMed>1</tMed></retConsStatServ>";
        }

        if (str_contains($request, '<envEvento')) {
            preg_match('/<chNFe>(\d{44})<\/chNFe>/', $request, $m);
            $prot = ++$this->protocol;
            $motivo = $this->cancelCode === '135' ? 'Evento registrado e vinculado a NF-e' : 'Rejeicao: Prazo de Cancelamento Superior ao Previsto na Legislacao';

            return "<retEnvEvento {$ns} versao=\"1.00\"><idLote>1</idLote><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><cOrgao>33</cOrgao><cStat>128</cStat><xMotivo>Lote de Evento Processado</xMotivo><retEvento versao=\"1.00\"><infEvento><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><cOrgao>33</cOrgao><cStat>{$this->cancelCode}</cStat><xMotivo>{$motivo}</xMotivo><chNFe>{$m[1]}</chNFe><tpEvento>110111</tpEvento><xEvento>Cancelamento</xEvento><nSeqEvento>1</nSeqEvento><dhRegEvento>{$now}</dhRegEvento><nProt>{$prot}</nProt></infEvento></retEvento></retEnvEvento>";
        }

        if (str_contains($request, '<enviNFe')) {
            preg_match('/Id="NFe(\d{44})"/', $request, $key);
            preg_match('/<DigestValue>([^<]+)<\/DigestValue>/', $request, $digest);

            if ($this->mode === 'reject') {
                return "<retEnviNFe {$ns} versao=\"4.00\"><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><cStat>104</cStat><xMotivo>Lote processado</xMotivo><cUF>33</cUF><dhRecbto>{$now}</dhRecbto><protNFe versao=\"4.00\"><infProt><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><chNFe>{$key[1]}</chNFe><dhRecbto>{$now}</dhRecbto><digVal>{$digest[1]}</digVal><cStat>{$this->rejectCode}</cStat><xMotivo>{$this->rejectMessage}</xMotivo></infProt></protNFe></retEnviNFe>";
            }

            $prot = ++$this->protocol;

            return "<retEnviNFe {$ns} versao=\"4.00\"><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><cStat>104</cStat><xMotivo>Lote processado</xMotivo><cUF>33</cUF><dhRecbto>{$now}</dhRecbto><protNFe versao=\"4.00\"><infProt><tpAmb>2</tpAmb><verAplic>FAKE</verAplic><chNFe>{$key[1]}</chNFe><dhRecbto>{$now}</dhRecbto><nProt>{$prot}</nProt><digVal>{$digest[1]}</digVal><cStat>100</cStat><xMotivo>Autorizado o uso da NF-e</xMotivo></infProt></protNFe></retEnviNFe>";
        }

        throw new RuntimeException('FakeSefaz: requisição não esperada');
    }

    public function lastRequestContaining(string $needle): ?string
    {
        foreach (array_reverse($this->requests) as $request) {
            if (str_contains($request, $needle)) {
                return $request;
            }
        }

        return null;
    }
}
