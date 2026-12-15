<?php

namespace App\Filament\Admin\Pages;

use App\Support\RetailSettings;
use App\Support\ScaleLabel;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Liga/desliga o módulo Varejo (mercadinho) e ajusta como o PDV se comporta.
 */
class RetailModuleSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationLabel = 'Módulo Varejo';

    protected static ?string $title = 'Módulo Varejo';

    protected static ?string $slug = 'modulo-varejo';

    protected static ?int $navigationSort = 11;

    protected string $view = 'filament.admin.pages.retail-module-settings';

    public ?array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return 'Configurações';
    }

    public function mount(): void
    {
        $company = Filament::getTenant();

        $this->form->fill(array_merge(
            ['retail_enabled' => $company->isRetail()],
            $company->retailSettings()->toArray(),
        ));
    }

    public function form(Schema $form): Schema
    {
        $enabled = fn (Get $get): bool => (bool) $get('retail_enabled');

        return $form
            ->schema([
                Section::make('Módulo Varejo')
                    ->description('Para mercadinho, mercearia e loja de balcão: libera a Frente de Caixa (PDV) com leitor de código de barras, o controle de caixa e a importação de produtos por planilha.')
                    ->schema([
                        Toggle::make('retail_enabled')
                            ->label('Ativar módulo Varejo nesta loja')
                            ->live(),
                        Toggle::make('hide_restaurant_modules')
                            ->label('Esconder do menu os módulos de restaurante (mesas)')
                            ->visible($enabled),
                    ]),

                Section::make('Caixa')
                    ->visible($enabled)
                    ->schema([
                        Toggle::make('require_open_register')
                            ->label('Exigir caixa aberto para vender')
                            ->helperText('Recomendado: permite conferir o dinheiro da gaveta no fechamento.'),
                        Toggle::make('block_without_stock')
                            ->label('Bloquear venda sem estoque')
                            ->helperText('Desligue enquanto o estoque ainda não estiver cadastrado direito.'),
                        Toggle::make('beep_on_scan')
                            ->label('Bipe sonoro ao adicionar produto'),
                    ])->columns(3),

                Section::make('Desconto e fiado')
                    ->visible($enabled)
                    ->schema([
                        Toggle::make('allow_discount')
                            ->label('Permitir desconto no PDV')
                            ->live(),
                        TextInput::make('max_discount_percent')
                            ->label('Desconto máximo por venda')
                            ->numeric()->minValue(0)->maxValue(100)->suffix('%')
                            ->visible(fn (Get $get) => (bool) $get('allow_discount')),
                        Toggle::make('allow_favored')
                            ->label('Permitir venda fiado no PDV')
                            ->live(),
                        TextInput::make('favored_due_days')
                            ->label('Vencimento do fiado')
                            ->numeric()->minValue(1)->maxValue(365)->suffix('dias')
                            ->visible(fn (Get $get) => (bool) $get('allow_favored')),
                    ])->columns(2),

                Section::make('Balança (etiqueta com código de barras)')
                    ->description('Para hortifruti, frios, açougue e padaria. A balança imprime uma etiqueta com código de barras que começa com o prefixo, traz o código do produto (PLU) e o preço ou o peso. Configure igual ao formato programado na balança.')
                    ->visible($enabled)
                    ->schema([
                        Toggle::make('scale_enabled')
                            ->label('Ler etiquetas da balança no PDV')
                            ->live()
                            ->columnSpanFull(),
                        TextInput::make('scale_prefix')
                            ->label('Prefixo')
                            ->helperText('Quase sempre 2.')
                            ->maxLength(2)->regex('/^\d{1,2}$/')
                            ->required(fn (Get $get) => (bool) $get('scale_enabled'))
                            ->visible(fn (Get $get) => (bool) $get('scale_enabled'))
                            ->live(onBlur: true),
                        Select::make('scale_code_length')
                            ->label('Dígitos do código do produto')
                            ->options([4 => '4 dígitos', 5 => '5 dígitos', 6 => '6 dígitos'])
                            ->selectablePlaceholder(false)
                            ->visible(fn (Get $get) => (bool) $get('scale_enabled'))
                            ->live(),
                        Select::make('scale_value_type')
                            ->label('A etiqueta traz')
                            ->options([ScaleLabel::VALUE_PRICE => 'O preço total (R$)', ScaleLabel::VALUE_WEIGHT => 'O peso (kg)'])
                            ->selectablePlaceholder(false)
                            ->visible(fn (Get $get) => (bool) $get('scale_enabled'))
                            ->live(),
                        Placeholder::make('scale_example')
                            ->label('Como fica a etiqueta')
                            ->visible(fn (Get $get) => (bool) $get('scale_enabled'))
                            ->content(fn (Get $get) => self::scaleExample($get))
                            ->columnSpanFull(),
                    ])->columns(3),

                Section::make('Validade')
                    ->description('Vale para os produtos marcados com "Controla validade" no cadastro.')
                    ->visible($enabled)
                    ->schema([
                        TextInput::make('expiry_alert_days')
                            ->label('Avisar quando faltar quantos dias para vencer')
                            ->numeric()->integer()->minValue(1)->maxValue(90)
                            ->suffix('dias')
                            ->required(),
                    ]),

                Section::make('Cupom')
                    ->description('O cupom do PDV é um comprovante simples, não fiscal.')
                    ->visible($enabled)
                    ->schema([
                        Toggle::make('auto_print_receipt')
                            ->label('Abrir impressão do cupom ao finalizar a venda'),
                        Textarea::make('receipt_header')
                            ->label('Texto no topo do cupom')
                            ->placeholder('Ex.: CNPJ, telefone, WhatsApp para entregas')
                            ->rows(2)->maxLength(200),
                        Textarea::make('receipt_footer')
                            ->label('Texto no rodapé do cupom')
                            ->rows(2)->maxLength(200),
                    ]),
            ])
            ->statePath('data');
    }

    private static function scaleExample(Get $get): HtmlString
    {
        $prefix = preg_replace('/\D/', '', (string) $get('scale_prefix')) ?: '2';
        $codeLength = (int) ($get('scale_code_length') ?: 4);
        $type = (string) ($get('scale_value_type') ?: ScaleLabel::VALUE_PRICE);
        $valueLength = 12 - strlen($prefix) - $codeLength;
        $label = new ScaleLabel($prefix, $codeLength, $type);
        $code = $label->make(12, $type === ScaleLabel::VALUE_WEIGHT ? 0.532 : 15.90);

        $pattern = e($prefix).' '.str_repeat('C', $codeLength).' '.str_repeat($type === ScaleLabel::VALUE_WEIGHT ? 'P' : 'V', $valueLength).' D';
        $meaning = $type === ScaleLabel::VALUE_WEIGHT
            ? 'P = peso em gramas'
            : 'V = preço total em centavos';

        return new HtmlString(
            '<code style="font-size:15px;letter-spacing:.08em">'.$pattern.'</code><br>'
            .'<span style="opacity:.75">C = código do produto na balança · '.$meaning.' · D = dígito verificador</span><br>'
            .'Exemplo: produto 12, '.($type === ScaleLabel::VALUE_WEIGHT ? '0,532 kg' : 'R$ 15,90').' → <code>'.$code.'</code>'
        );
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $company = Filament::getTenant();

        $settings = array_intersect_key($data, RetailSettings::DEFAULTS);
        // Mantém o que estava salvo para campos escondidos (módulo desligado).
        $settings = array_merge($company->retailSettings()->toArray(), $settings);

        $settings['scale_code_length'] = (int) ($settings['scale_code_length'] ?? 4);
        $settings['scale_prefix'] = (string) ($settings['scale_prefix'] ?? '2');

        foreach (['max_discount_percent', 'favored_due_days', 'expiry_alert_days'] as $numeric) {
            $settings[$numeric] = (float) ($settings[$numeric] ?? RetailSettings::DEFAULTS[$numeric]);
        }

        $company->update([
            'retail_enabled' => (bool) ($data['retail_enabled'] ?? false),
            'retail_settings' => (new RetailSettings($settings))->toArray(),
        ]);

        Notification::make()->title('Configurações do Varejo salvas!')->success()->send();

        // Recarrega para o menu lateral refletir o módulo ligado/desligado.
        $this->redirect(static::getUrl());
    }
}
