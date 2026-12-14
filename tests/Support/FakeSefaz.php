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

    /** Distribuição DF-e: chave => XML completo (nfeProc) das notas de compra. */
    public array $dfeDocs = [];

    /** Chaves com ciência da operação registrada. */
    public array $manifested = [];

    /** normal | blocked (656) */
    public string $dfeMode = 'normal';

    /** Quantas consultas pela chave até a SEFAZ liberar o XML depois da ciência. */
    public int $releaseAfterQueries = 0;

    private array $queries = [];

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

        if (str_contains($request, '<distDFeInt')) {
            return $this->distribution($request, $now, $ns);
        }

        if (str_contains($request, '<envEvento') && str_contains($request, '<tpEvento>210210</tpEvento>')) {
            preg_match('/<chNFe>(\d{44})<\/chNFe>/', $request, $m);
            $already = in_array($m[1], $this->manifested, true);
            $this->manifested[] = $m[1];
            $cStat = $already ? '573' : '135';
            $prot = ++$this->protocol;

            return "<retEnvEvento {$ns} versao=\"1.00\"><idLote>1</idLote><tpAmb>1</tpAmb><verAplic>FAKE</verAplic><cOrgao>91</cOrgao><cStat>128</cStat><xMotivo>Lote de Evento Processado</xMotivo><retEvento versao=\"1.00\"><infEvento><tpAmb>1</tpAmb><verAplic>FAKE</verAplic><cOrgao>91</cOrgao><cStat>{$cStat}</cStat><xMotivo>Evento registrado</xMotivo><chNFe>{$m[1]}</chNFe><tpEvento>210210</tpEvento><nSeqEvento>1</nSeqEvento><dhRegEvento>{$now}</dhRegEvento><nProt>{$prot}</nProt></infEvento></retEvento></retEnvEvento>";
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

    private function distribution(string $request, string $now, string $ns): string
    {
        $ret = fn (string $cStat, string $motivo, string $body = '', int $ult = 0, int $max = 0) => "<retDistDFeInt {$ns} versao=\"1.01\"><tpAmb>1</tpAmb><verAplic>FAKE</verAplic><cStat>{$cStat}</cStat><xMotivo>{$motivo}</xMotivo><dhResp>{$now}</dhResp><ultNSU>".str_pad((string) $ult, 15, '0', STR_PAD_LEFT).'</ultNSU><maxNSU>'.str_pad((string) $max, 15, '0', STR_PAD_LEFT)."</maxNSU>{$body}</retDistDFeInt>";
        $zip = fn (int $nsu, string $schema, string $xml) => '<docZip NSU="'.str_pad((string) $nsu, 15, '0', STR_PAD_LEFT)."\" schema=\"{$schema}\">".base64_encode(gzencode($xml)).'</docZip>';

        if ($this->dfeMode === 'blocked') {
            return $ret('656', 'Rejeicao: Consumo Indevido');
        }

        if (preg_match('/<chNFe>(\d{44})<\/chNFe>/', $request, $m)) {
            $key = $m[1];

            if (! isset($this->dfeDocs[$key])) {
                return $ret('640', 'Rejeicao: CNPJ/CPF do interessado nao possui permissao para consultar esta NF-e');
            }

            if (! in_array($key, $this->manifested, true)) {
                return $ret('633', 'Rejeicao: NF-e indisponivel para download devido a ausencia de Manifestacao do Destinatario');
            }

            $this->queries[$key] = ($this->queries[$key] ?? 0) + 1;
            if ($this->queries[$key] <= $this->releaseAfterQueries) {
                return $ret('137', 'Nenhum documento localizado');
            }

            return $ret('138', 'Documento localizado', '<loteDistDFeInt>'.$zip(1, 'procNFe_v4.00.xsd', $this->dfeDocs[$key]).'</loteDistDFeInt>', 1, 1);
        }

        preg_match('/<ultNSU>(\d+)<\/ultNSU>/', $request, $m);
        $ult = (int) ($m[1] ?? 0);
        $all = array_values($this->dfeDocs);
        $max = count($all);

        if ($ult >= $max) {
            return $ret('137', 'Nenhum documento localizado', '', $max, $max);
        }

        $body = '';
        foreach (array_slice($all, $ult, 50, true) as $i => $xml) {
            preg_match('/Id="NFe(\d{44})"/', $xml, $k);
            preg_match('/<emit>.*?<CNPJ>(\d+)<\/CNPJ>.*?<xNome>([^<]+)<\/xNome>/s', $xml, $e);
            preg_match('/<vNF>([^<]+)<\/vNF>/', $xml, $v);
            $res = "<resNFe xmlns=\"http://www.portalfiscal.inf.br/nfe\" versao=\"1.01\"><chNFe>{$k[1]}</chNFe><CNPJ>{$e[1]}</CNPJ><xNome>{$e[2]}</xNome><IE>123</IE><dhEmi>2026-12-14T10:30:00-03:00</dhEmi><tpNF>1</tpNF><vNF>{$v[1]}</vNF><digVal>x</digVal><dhRecbto>{$now}</dhRecbto><nProt>1</nProt><cSitNFe>1</cSitNFe></resNFe>";
            $body .= $zip($i + 1, 'resNFe_v1.01.xsd', $res);
        }

        return $ret('138', 'Documento localizado', "<loteDistDFeInt>{$body}</loteDistDFeInt>", $max, $max);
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
