<?php

namespace App\Services\Retail;

use App\Filament\Admin\Pages\NfceSettings;
use App\Filament\Admin\Pages\RetailModuleSettings;
use App\Filament\Admin\Resources\ProductResource;
use App\Models\Company;
use App\Models\CompanyFiscalSetting;
use App\Models\FiscalDocument;
use App\Models\Product;
use App\Support\ProductPendency;

/**
 * "Está tudo pronto para abrir a loja?" — o que trava ou atrapalha a venda
 * no primeiro dia, com o link para resolver cada item.
 *
 * Status: ok · todo (trava a venda ou a nota) · warn (atrapalha, não trava).
 */
class OpeningChecklist
{
    public const OK = 'ok';

    public const TODO = 'todo';

    public const WARN = 'warn';

    /**
     * @return array<string, array<int, array{key: string, title: string, status: string, detail: string, url: ?string, link: ?string}>>
     */
    public function sections(Company $company): array
    {
        return [
            'Produtos' => $this->products($company),
            'Nota fiscal (NFC-e)' => $this->fiscal($company),
            'Pagamento' => $this->payment($company),
        ];
    }

    /** @return array{todo: int, warn: int} */
    public function summary(Company $company): array
    {
        $items = array_merge(...array_values($this->sections($company)));

        return [
            'todo' => count(array_filter($items, fn ($i) => $i['status'] === self::TODO)),
            'warn' => count(array_filter($items, fn ($i) => $i['status'] === self::WARN)),
        ];
    }

    private function products(Company $company): array
    {
        $active = Product::where('company_id', $company->id)->where('active', true)->count();
        $items = [];

        $items[] = $this->item('products', 'Produtos cadastrados', $active > 0 ? self::OK : self::TODO,
            $active > 0 ? self::plural($active, 'produto ativo', 'produtos ativos').'.' : 'Nenhum produto ativo. Importe a planilha em Produtos › Importar planilha.',
            ProductResource::getUrl('index', tenant: $company), 'Abrir produtos');

        if ($active === 0) {
            return $items;
        }

        $items[] = $this->pendency($company, ProductPendency::NO_PRICE, 'Preço de venda', self::TODO,
            'sem preço. O caixa não consegue vender.', 'Todos têm preço.');

        $nfceOn = (bool) CompanyFiscalSetting::where('company_id', $company->id)->value('nfce_enabled');
        $items[] = $this->pendency($company, ProductPendency::NO_NCM, 'NCM dos produtos', $nfceOn ? self::TODO : self::WARN,
            $nfceOn ? 'sem NCM. Com a NFC-e ligada, o caixa não deixa vender esses itens.' : 'sem NCM. Quando a NFC-e for ligada, eles não poderão ser vendidos.',
            'Todos têm NCM.');

        if ($company->retailSettings()->bool('scale_enabled')) {
            $items[] = $this->pendency($company, ProductPendency::WEIGHED_WITHOUT_SCALE_CODE, 'Código da balança', self::WARN,
                'vendido por quilo sem código da balança. A etiqueta da balança não será reconhecida no caixa.',
                'Todos os produtos por quilo têm código da balança.');
        }

        $blocks = $company->retailSettings()->bool('block_without_stock');
        $items[] = $this->pendency($company, ProductPendency::NO_STOCK, 'Estoque', $blocks ? self::TODO : self::WARN,
            $blocks ? 'com estoque zerado. A loja bloqueia venda sem estoque, então eles não passam no caixa.' : 'com estoque zerado. A venda passa, mas o estoque fica negativo no controle.',
            'Todos têm estoque.');

        return $items;
    }

    private function fiscal(Company $company): array
    {
        $settings = CompanyFiscalSetting::where('company_id', $company->id)->first();
        $url = NfceSettings::getUrl(tenant: $company);

        if (! $settings) {
            return [$this->item('nfce_config', 'Configuração da NFC-e', self::TODO,
                'Ainda não configurada: dados da empresa, certificado A1 e CSC.', $url, 'Configurar NFC-e')];
        }

        $items = [];
        $missing = $settings->missingRequirements();

        $items[] = $this->item('nfce_config', 'Configuração da NFC-e', $missing ? self::TODO : self::OK,
            $missing ? 'Falta: '.implode('; ', $missing).'.' : 'Dados da empresa, certificado e CSC preenchidos.',
            $url, $missing ? 'Completar' : null);

        if ($settings->hasCertificate() && ! $settings->certificateExpired() && $settings->certificate_valid_until
            && now()->diffInDays($settings->certificate_valid_until, false) < 30) {
            $items[] = $this->item('certificate', 'Validade do certificado', self::WARN,
                'O certificado vence em '.$settings->certificate_valid_until->format('d/m/Y').'. Renove antes para não parar de emitir.', $url, null);
        }

        $tested = $this->authorizedNotes($company, CompanyFiscalSetting::ENV_HOMOLOGATION) > 0;
        $production = $this->authorizedNotes($company, CompanyFiscalSetting::ENV_PRODUCTION) > 0;
        $items[] = $this->item('nfce_test', 'Nota de teste', $tested || $production ? self::OK : self::TODO,
            $tested || $production ? 'Já saiu nota autorizada pela SEFAZ.' : 'Faça uma venda de teste com a NFC-e em homologação e confira se a nota é autorizada e impressa.',
            $url, null);

        $inProduction = $settings->environment === CompanyFiscalSetting::ENV_PRODUCTION;
        $items[] = $this->item('nfce_production', 'Ambiente de produção', $inProduction ? self::OK : self::TODO,
            $inProduction ? 'As notas valem.' : 'Está em homologação: as notas saem sem valor fiscal. Depois do teste, passe para produção com o CSC de produção.',
            $url, $inProduction ? null : 'Trocar ambiente');

        $items[] = $this->item('nfce_enabled', 'NFC-e ligada no caixa', $settings->nfce_enabled ? self::OK : self::TODO,
            $settings->nfce_enabled ? 'Cada venda do caixa emite a nota.' : 'Desligada: as vendas saem sem nota.',
            $url, $settings->nfce_enabled ? null : 'Ligar');

        return $items;
    }

    private function payment(Company $company): array
    {
        $pix = $company->retailSettings()->pixEnabled();

        return [$this->item('pix', 'Pix no caixa', $pix ? self::OK : self::WARN,
            $pix ? 'O caixa mostra o QR Code do Pix com o valor da compra.' : 'Sem chave Pix: o caixa não mostra o QR Code e o cliente digita a chave na mão.',
            RetailModuleSettings::getUrl(tenant: $company), $pix ? null : 'Cadastrar chave Pix')];
    }

    private function pendency(Company $company, string $pendency, string $title, string $status, string $problem, string $fine): array
    {
        $count = ProductPendency::count($company->id, $pendency);

        return $this->item($pendency, $title, $count ? $status : self::OK,
            $count ? self::plural($count, 'produto', 'produtos').' '.$problem : $fine,
            $count ? ProductResource::getUrl('index', ['filters' => ['pendencia' => ['value' => $pendency]]], tenant: $company) : null,
            $count ? 'Ver '.self::plural($count, 'produto', 'produtos') : null);
    }

    private function authorizedNotes(Company $company, int $environment): int
    {
        return FiscalDocument::where('company_id', $company->id)->where('environment', $environment)
            ->where('status', FiscalDocument::STATUS_AUTHORIZED)->count();
    }

    private function item(string $key, string $title, string $status, string $detail, ?string $url, ?string $link): array
    {
        return compact('key', 'title', 'status', 'detail', 'url', 'link');
    }

    private static function plural(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }
}
