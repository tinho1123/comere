<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Concerns\RequiresPermission;
use App\Models\Product;
use App\Services\Retail\CounterDiagnosis;
use App\Support\RetailSettings;
use App\Support\ScaleLabel;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Teste do balcão antes de abrir: impressora térmica (largura da bobina e
 * pop-up), leitor de código de barras (velocidade e Enter no fim) e
 * etiqueta da balança — tudo com a mesma regra que o caixa usa.
 */
class CounterTest extends Page
{
    use RequiresPermission;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static ?string $navigationLabel = 'Teste do balcão';

    protected static ?string $title = 'Teste do balcão';

    protected static ?string $slug = 'teste-do-balcao';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.admin.pages.counter-test';

    public int $paper = 80;

    public static function getNavigationGroup(): ?string
    {
        return 'Varejo';
    }

    public static function canAccessScreen(): bool
    {
        return (bool) Filament::getTenant()?->isRetail();
    }

    public function mount(): void
    {
        $this->paper = Filament::getTenant()->retailSettings()->paperWidth();
    }

    public function setPaper(int $width): void
    {
        $company = Filament::getTenant();
        $this->paper = $width === 58 ? 58 : 80;

        $settings = array_merge($company->retailSettings()->toArray(), ['receipt_paper_width' => $this->paper]);
        $company->update(['retail_settings' => (new RetailSettings($settings))->toArray()]);

        Notification::make()->title("Bobina de {$this->paper} mm salva")
            ->body('Vale para o cupom, o DANFCE e o fechamento de caixa. Imprima o teste de novo para conferir.')
            ->success()->send();
    }

    /** Chamado pelo campo de leitura (Alpine) a cada Enter. */
    public function inspect(string $code): array
    {
        return app(CounterDiagnosis::class)->inspect(Filament::getTenant(), mb_substr($code, 0, 100));
    }

    public function printUrl(): string
    {
        return route('admin.pos.test-print', ['company' => Filament::getTenant()->uuid, 'print' => 1]);
    }

    /**
     * @return array{enabled: bool, summary: string, example: ?array{name: string, code: int, label: string, value: string}}
     */
    public function scale(): array
    {
        $company = Filament::getTenant();
        $settings = $company->retailSettings();
        $label = $settings->scaleLabel();

        if (! $label) {
            return ['enabled' => false, 'summary' => 'Desligada. Ligue em Configurações do Varejo se a balança imprime etiqueta com código de barras.', 'example' => null];
        }

        $weight = $label->valueType === ScaleLabel::VALUE_WEIGHT;
        $summary = "Prefixo {$label->prefix} · código do produto com {$label->codeLength} dígitos · a etiqueta traz "
            .($weight ? 'o peso' : 'o preço total');

        $product = Product::where('company_id', $company->id)->where('active', true)
            ->whereNotNull('scale_code')->orderBy('scale_code')->first();

        $example = null;
        if ($product && $product->scale_code < 10 ** $label->codeLength) {
            $value = $weight ? 0.5 : round(max($product->salePrice(), 0.01) * 0.5, 2);
            $example = [
                'name' => $product->name,
                'code' => $product->scale_code,
                'label' => $label->make($product->scale_code, $value),
                'value' => $weight ? '0,500 kg' : 'R$ '.number_format($value, 2, ',', '.'),
            ];
        }

        return ['enabled' => true, 'summary' => $summary, 'example' => $example];
    }
}
