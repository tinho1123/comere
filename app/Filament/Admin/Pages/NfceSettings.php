<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Concerns\RequiresPermission;
use App\Models\CompanyFiscalSetting;
use App\Models\FiscalDocument;
use App\Services\Fiscal\NfceService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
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
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Configuração da NFC-e da loja (#94). A emissão só liga quando tudo o que
 * a SEFAZ exige está preenchido e o certificado é válido.
 */
class NfceSettings extends Page implements HasForms
{
    use InteractsWithForms;
    use RequiresPermission;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-check';

    protected static ?string $navigationLabel = 'Nota Fiscal (NFC-e)';

    protected static ?string $title = 'Nota Fiscal do Consumidor (NFC-e)';

    protected static ?string $slug = 'nfce';

    protected static ?int $navigationSort = 12;

    protected string $view = 'filament.admin.pages.nfce-settings';

    public ?array $data = [];

    public static function getNavigationGroup(): ?string
    {
        return 'Configurações';
    }

    public static function canAccessScreen(): bool
    {
        return (bool) Filament::getTenant()?->isRetail();
    }

    public function settings(): ?CompanyFiscalSetting
    {
        return CompanyFiscalSetting::where('company_id', Filament::getTenant()->id)->first();
    }

    public function mount(): void
    {
        $company = Filament::getTenant();
        $settings = $this->settings();

        $defaults = $settings ? $settings->only([
            'nfce_enabled', 'environment', 'cnpj', 'state_registration', 'legal_name', 'trade_name', 'tax_regime',
            'street', 'number', 'complement', 'district', 'city', 'city_ibge_code', 'state', 'zip', 'phone', 'csc_id',
            'nfce_series', 'nfce_next_number', 'default_cfop', 'default_csosn', 'default_cst', 'default_icms_rate',
            'cancel_window_minutes',
        ]) : [
            'nfce_enabled' => false,
            'environment' => CompanyFiscalSetting::ENV_HOMOLOGATION,
            'tax_regime' => CompanyFiscalSetting::REGIME_SIMPLES,
            'trade_name' => $company->name,
            'street' => $company->address_street,
            'number' => $company->address_number,
            'complement' => $company->address_complement,
            'district' => $company->address_neighborhood,
            'city' => $company->address_city,
            'state' => $company->address_state,
            'zip' => preg_replace('/\D/', '', (string) $company->address_zip),
            'nfce_series' => 1,
            'nfce_next_number' => 1,
            'default_cfop' => '5102',
            'default_csosn' => '102',
            'default_cst' => '00',
            'default_icms_rate' => 0,
            'cancel_window_minutes' => 30,
        ];

        $this->form->fill($defaults);
    }

    public function form(Schema $form): Schema
    {
        return $form->schema([
            Section::make('Situação')
                ->schema([
                    Placeholder::make('status')
                        ->hiddenLabel()
                        ->content(fn () => $this->statusHtml()),
                    Toggle::make('nfce_enabled')
                        ->label('Emitir NFC-e nas vendas do PDV')
                        ->helperText('Só liga quando não houver pendências acima.'),
                    Select::make('environment')
                        ->label('Ambiente')
                        ->options([
                            CompanyFiscalSetting::ENV_HOMOLOGATION => 'Homologação (testes, sem valor fiscal)',
                            CompanyFiscalSetting::ENV_PRODUCTION => 'Produção (notas valendo)',
                        ])
                        ->selectablePlaceholder(false)
                        ->helperText('Comece em homologação, faça algumas vendas de teste e só depois passe para produção.')
                        ->required(),
                ])->columns(2),

            Section::make('Dados da empresa')
                ->description('Como estão no cadastro da SEFAZ (cartão CNPJ e inscrição estadual).')
                ->schema([
                    TextInput::make('cnpj')->label('CNPJ')->mask('99.999.999/9999-99')
                        ->formatStateUsing(fn ($state) => $state ? CompanyFiscalSetting::formatCnpj($state) : null)
                        ->dehydrateStateUsing(fn ($state) => preg_replace('/\D/', '', (string) $state) ?: null)
                        ->rule('regex:/^\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}$/'),
                    TextInput::make('state_registration')->label('Inscrição estadual')->maxLength(20),
                    Select::make('tax_regime')->label('Regime tributário')->options(CompanyFiscalSetting::regimeOptions())->selectablePlaceholder(false)->required()->live(),
                    TextInput::make('legal_name')->label('Razão social')->maxLength(60)->columnSpan(2),
                    TextInput::make('trade_name')->label('Nome fantasia')->maxLength(60),
                    TextInput::make('street')->label('Logradouro')->maxLength(60)->columnSpan(2),
                    TextInput::make('number')->label('Número')->maxLength(20),
                    TextInput::make('complement')->label('Complemento')->maxLength(60),
                    TextInput::make('district')->label('Bairro')->maxLength(60),
                    TextInput::make('zip')->label('CEP')->mask('99999-999')
                        ->dehydrateStateUsing(fn ($state) => preg_replace('/\D/', '', (string) $state) ?: null),
                    TextInput::make('city')->label('Cidade')->maxLength(60),
                    TextInput::make('city_ibge_code')->label('Código IBGE da cidade')->mask('9999999')
                        ->helperText('Cabo Frio: 3300704'),
                    TextInput::make('state')->label('UF')->maxLength(2)
                        ->dehydrateStateUsing(fn ($state) => strtoupper((string) $state) ?: null),
                    TextInput::make('phone')->label('Telefone')->tel()->maxLength(20),
                ])->columns(3),

            Section::make('Certificado digital A1')
                ->description('O arquivo .pfx (ou .p12) e a senha. Fica guardado criptografado. Serve para emitir a NFC-e e para buscar na SEFAZ as notas de compra (entrada pelo código de barras do DANFE). Certificado A3 (cartão/token) não funciona em sistema na nuvem.')
                ->schema([
                    FileUpload::make('certificate_file')
                        ->label(fn () => $this->settings()?->hasCertificate() ? 'Trocar certificado' : 'Arquivo do certificado')
                        ->acceptedFileTypes(['application/x-pkcs12', 'application/pkcs12', 'application/octet-stream', '.pfx', '.p12'])
                        ->maxSize(100)
                        ->storeFiles(false)
                        ->dehydrated(false),
                    TextInput::make('certificate_password')
                        ->label('Senha do certificado')
                        ->password()
                        ->revealable()
                        ->placeholder(fn () => $this->settings()?->hasCertificate() ? '•••••• (deixe em branco para manter)' : null)
                        ->dehydrated(false),
                ])->columns(2),

            Section::make('CSC (código de segurança do contribuinte)')
                ->description('Gerado no site da SEFAZ do estado. Vai no QR Code de cada NFC-e. Use o CSC do mesmo ambiente escolhido acima.')
                ->schema([
                    TextInput::make('csc_id')->label('ID do token (CSC ID)')->maxLength(10)->placeholder('Ex.: 000001'),
                    TextInput::make('csc')->label('CSC')->password()->revealable()->dehydrated(false)
                        ->placeholder(fn () => filled($this->settings()?->csc) ? '•••••• (deixe em branco para manter)' : null),
                ])->columns(2),

            Section::make('Numeração')
                ->description('Se a loja já emitia NFC-e em outro sistema, use outra série ou continue do próximo número de lá. Número repetido é recusado pela SEFAZ.')
                ->schema([
                    TextInput::make('nfce_series')->label('Série')->numeric()->integer()->minValue(1)->maxValue(999)->required(),
                    TextInput::make('nfce_next_number')->label('Próximo número')->numeric()->integer()->minValue(1)->required(),
                    TextInput::make('cancel_window_minutes')->label('Prazo para cancelar (minutos)')->numeric()->integer()->minValue(1)->maxValue(1440)
                        ->helperText('RJ: 30 minutos.')->required(),
                ])->columns(3),

            Section::make('Tributação padrão')
                ->description('Usada nos produtos que não têm regra própria no cadastro. Confirme estes códigos com o contador.')
                ->schema([
                    TextInput::make('default_cfop')->label('CFOP')->mask('9999')->required()->helperText('Venda de mercadoria: 5102. Com ST: 5405.'),
                    TextInput::make('default_csosn')->label('CSOSN (Simples)')->mask('999')->required()
                        ->visible(fn (Get $get) => (int) $get('tax_regime') !== CompanyFiscalSetting::REGIME_NORMAL)
                        ->helperText('Comum: 102 (sem crédito). Com ST: 500.'),
                    TextInput::make('default_cst')->label('CST do ICMS')->mask('99')->required()
                        ->visible(fn (Get $get) => (int) $get('tax_regime') === CompanyFiscalSetting::REGIME_NORMAL),
                    TextInput::make('default_icms_rate')->label('Alíquota de ICMS (%)')->numeric()->minValue(0)->maxValue(100)
                        ->visible(fn (Get $get) => (int) $get('tax_regime') === CompanyFiscalSetting::REGIME_NORMAL)
                        ->helperText('RJ: alíquota geral 20% + 2% de FECP — confirme com o contador.'),
                ])->columns(3),
        ])->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('test_connection')
                ->label('Testar comunicação com a SEFAZ')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->visible(fn () => (bool) $this->settings()?->hasCertificate())
                ->action(function () {
                    $result = app(NfceService::class)->serviceStatus($this->settings());

                    Notification::make()
                        ->title($result['ok'] ? 'SEFAZ respondendo' : 'Falha na comunicação')
                        ->body(trim($result['code'].' '.$result['message']))
                        ->{$result['ok'] ? 'success' : 'danger'}()
                        ->send();
                }),
        ];
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $raw = $this->data;
        $company = Filament::getTenant();
        $settings = $this->settings() ?? new CompanyFiscalSetting(['company_id' => $company->id]);
        $service = app(NfceService::class);

        $wantsEnabled = (bool) ($state['nfce_enabled'] ?? false);
        unset($state['nfce_enabled']);

        $previousEnvironment = $settings->exists ? $settings->environment : null;
        $previousNumber = $settings->exists ? $settings->nfce_next_number : null;
        $settings->fill($state);

        if (filled($raw['csc'] ?? null)) {
            $settings->csc = trim($raw['csc']);
            $settings->csc_environment = $settings->environment;
        }

        $numberNote = $this->followNumberingOfEnvironment($settings, $previousEnvironment, $previousNumber);

        $file = collect($raw['certificate_file'] ?? [])->first();
        $password = (string) ($raw['certificate_password'] ?? '');

        try {
            if ($file instanceof TemporaryUploadedFile) {
                $pfx = (string) file_get_contents($file->getRealPath());

                if ($password === '' && $settings->hasCertificate()) {
                    $password = (string) $settings->certificate_password;
                }

                $info = $service->inspectCertificate($pfx, $password);
                $settings->certificate = base64_encode($pfx);
                $settings->certificate_password = $password;
                $this->applyCertificateInfo($settings, $info);
            } elseif ($password !== '' && $settings->hasCertificate()) {
                $info = $service->inspectCertificate(base64_decode($settings->certificate), $password);
                $settings->certificate_password = $password;
                $this->applyCertificateInfo($settings, $info);
            } elseif ($password !== '') {
                throw ValidationException::withMessages(['data.certificate_file' => 'Envie o arquivo do certificado junto com a senha.']);
            }
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['data.certificate_password' => collect($e->errors())->flatten()->first()]);
        }

        $settings->nfce_enabled = false;
        $settings->save();

        if ($numberNote) {
            Notification::make()->title('Ambiente trocado')->body($numberNote)->info()->persistent()->send();
        }

        if ($wantsEnabled) {
            $missing = $settings->missingRequirements();

            if ($missing) {
                $this->data['nfce_enabled'] = false;
                Notification::make()
                    ->title('Configuração salva, mas a NFC-e continua desligada')
                    ->body("Falta:\n• ".implode("\n• ", $missing))
                    ->warning()->persistent()->send();

                return;
            }

            $settings->update(['nfce_enabled' => true]);
        }

        Notification::make()
            ->title($settings->nfce_enabled ? 'NFC-e ativada' : 'Configuração salva')
            ->body($settings->nfce_enabled && $settings->environment === CompanyFiscalSetting::ENV_HOMOLOGATION
                ? 'Ambiente de homologação: as notas saem sem valor fiscal.' : null)
            ->success()->send();

        $this->data['certificate_password'] = null;
        $this->data['csc'] = null;
        $this->data['certificate_file'] = [];
    }

    /**
     * A numeração é contada por ambiente na SEFAZ. Ao trocar de ambiente
     * (sem o lojista mexer no número na mesma hora), o próximo número passa
     * a ser o seguinte ao último daquele ambiente e série — em produção,
     * normalmente 1. Assim as notas de teste não deixam buraco na produção.
     */
    private function followNumberingOfEnvironment(CompanyFiscalSetting $settings, ?int $previousEnvironment, ?int $previousNumber): ?string
    {
        if ($previousEnvironment === null || $previousEnvironment === $settings->environment || $settings->nfce_next_number !== $previousNumber) {
            return null;
        }

        $last = (int) FiscalDocument::where('company_id', $settings->company_id)->where('model', '65')
            ->where('environment', $settings->environment)->where('series', $settings->nfce_series)->max('number');

        $settings->nfce_next_number = $last + 1;
        $this->data['nfce_next_number'] = $settings->nfce_next_number;

        return 'Numeração de '.CompanyFiscalSetting::environmentLabel($settings->environment).': a próxima nota é a nº '
            .$settings->nfce_next_number.' da série '.$settings->nfce_series.'. As notas do outro ambiente não contam.'
            .' Se a loja já emitia NFC-e em outro sistema, ajuste o número e salve de novo.';
    }

    private function applyCertificateInfo(CompanyFiscalSetting $settings, array $info): void
    {
        if ($info['expired']) {
            throw ValidationException::withMessages(['certificate' => 'Este certificado venceu em '.$info['valid_until']->format('d/m/Y').'.']);
        }

        $settings->certificate_cnpj = $info['cnpj'];
        $settings->certificate_holder = mb_substr($info['holder'], 0, 255);
        $settings->certificate_valid_until = $info['valid_until'];
    }

    private function statusHtml(): HtmlString
    {
        $settings = $this->settings();
        $lines = [];

        if (! $settings) {
            return new HtmlString('<span style="opacity:.7">Preencha os dados abaixo e salve.</span>');
        }

        $lines[] = $settings->nfce_enabled
            ? '<b style="color:#10b981">● NFC-e ativa</b> — '.($settings->environment === CompanyFiscalSetting::ENV_PRODUCTION ? 'produção' : 'homologação (sem valor fiscal)')
            : '<b style="color:#f59e0b">● NFC-e desligada</b> — as vendas saem só com o cupom não fiscal';

        if ($settings->hasCertificate()) {
            $lines[] = 'Certificado: '.e($settings->certificate_holder ?: 'A1')
                .($settings->certificate_cnpj ? ' · CNPJ '.e(CompanyFiscalSetting::formatCnpj($settings->certificate_cnpj)) : '')
                .($settings->certificate_valid_until ? ' · válido até '.$settings->certificate_valid_until->format('d/m/Y') : '');

            if ($settings->certificate_valid_until && now()->diffInDays($settings->certificate_valid_until, false) < 30 && ! $settings->certificateExpired()) {
                $lines[] = '<b style="color:#f59e0b">O certificado vence em menos de 30 dias.</b>';
            }
        }

        $missing = $settings->missingRequirements();
        if ($missing) {
            $lines[] = '<b>Pendências:</b> '.e(implode(' · ', $missing));
        } else {
            $lines[] = '<span style="color:#10b981">Tudo preenchido.</span> Próxima NFC-e: série '.$settings->nfce_series.', nº '.$settings->nfce_next_number.'.';
        }

        return new HtmlString(implode('<br>', $lines));
    }
}
