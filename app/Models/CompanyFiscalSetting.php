<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configuração fiscal da loja para emitir NFC-e.
 * Certificado A1, senha e CSC ficam criptografados no banco (APP_KEY).
 */
class CompanyFiscalSetting extends Model
{
    public const ENV_PRODUCTION = 1;

    public const ENV_HOMOLOGATION = 2;

    public const REGIME_SIMPLES = 1;

    public const REGIME_SIMPLES_EXCESS = 2;

    public const REGIME_NORMAL = 3;

    public const REGIME_MEI = 4;

    protected $fillable = [
        'company_id', 'nfce_enabled', 'environment', 'cnpj', 'state_registration', 'legal_name', 'trade_name',
        'tax_regime', 'street', 'number', 'complement', 'district', 'city', 'city_ibge_code', 'state', 'zip', 'phone',
        'csc_id', 'csc', 'csc_environment', 'certificate', 'certificate_password', 'certificate_cnpj', 'certificate_holder',
        'certificate_valid_until', 'nfce_series', 'nfce_next_number', 'default_cfop', 'default_csosn', 'default_cst',
        'default_icms_rate', 'cancel_window_minutes', 'dfe_last_nsu', 'dfe_next_sync_at',
    ];

    protected $hidden = ['csc', 'certificate', 'certificate_password'];

    protected $casts = [
        'nfce_enabled' => 'boolean',
        'environment' => 'integer',
        'csc_environment' => 'integer',
        'tax_regime' => 'integer',
        'csc' => 'encrypted',
        'certificate' => 'encrypted',
        'certificate_password' => 'encrypted',
        'certificate_valid_until' => 'datetime',
        'nfce_series' => 'integer',
        'nfce_next_number' => 'integer',
        'default_icms_rate' => 'decimal:2',
        'cancel_window_minutes' => 'integer',
        'dfe_last_nsu' => 'integer',
        'dfe_next_sync_at' => 'datetime',
    ];

    public static function regimeOptions(): array
    {
        return [
            self::REGIME_SIMPLES => 'Simples Nacional',
            self::REGIME_SIMPLES_EXCESS => 'Simples Nacional — excesso de sublimite',
            self::REGIME_NORMAL => 'Regime Normal (Lucro Presumido / Real)',
            self::REGIME_MEI => 'MEI',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isSimples(): bool
    {
        return in_array($this->tax_regime, [self::REGIME_SIMPLES, self::REGIME_SIMPLES_EXCESS, self::REGIME_MEI], true);
    }

    public function hasCertificate(): bool
    {
        return ! empty($this->certificate) && ! empty($this->certificate_password);
    }

    public function certificateExpired(): bool
    {
        return $this->certificate_valid_until !== null && $this->certificate_valid_until->isPast();
    }

    /**
     * O que ainda falta para poder emitir. Vazio = pronto.
     *
     * @return array<int, string>
     */
    /**
     * O que falta para buscar notas de compra na SEFAZ (Distribuição DF-e).
     * Precisa só do certificado e do CNPJ/UF — não depende da NFC-e estar ligada.
     *
     * @return array<int, string>
     */
    public function dfeMissingRequirements(): array
    {
        $missing = [];

        if (blank($this->cnpj)) {
            $missing[] = 'CNPJ';
        }

        if (blank($this->state)) {
            $missing[] = 'UF';
        }

        if (! $this->hasCertificate()) {
            $missing[] = 'Certificado digital A1 e senha';
        } elseif ($this->certificateExpired()) {
            $missing[] = 'Certificado digital vencido em '.$this->certificate_valid_until->format('d/m/Y');
        }

        return $missing;
    }

    public function canUseDfe(): bool
    {
        return $this->dfeMissingRequirements() === [];
    }

    public static function formatCnpj(?string $value): ?string
    {
        $d = preg_replace('/\D/', '', (string) $value);

        return strlen($d) === 14
            ? substr($d, 0, 2).'.'.substr($d, 2, 3).'.'.substr($d, 5, 3).'/'.substr($d, 8, 4).'-'.substr($d, 12)
            : ($value ?: null);
    }

    public function missingRequirements(): array
    {
        $missing = [];

        foreach ([
            'cnpj' => 'CNPJ',
            'state_registration' => 'Inscrição estadual',
            'legal_name' => 'Razão social',
            'street' => 'Endereço (logradouro)',
            'number' => 'Número do endereço',
            'district' => 'Bairro',
            'city' => 'Cidade',
            'city_ibge_code' => 'Código IBGE da cidade',
            'state' => 'UF',
            'zip' => 'CEP',
            'csc_id' => 'ID do CSC (token)',
            'csc' => 'CSC (código de segurança do contribuinte)',
        ] as $field => $label) {
            if (blank($this->{$field})) {
                $missing[] = $label;
            }
        }

        if (filled($this->csc) && $this->csc_environment !== null && $this->csc_environment !== $this->environment) {
            $missing[] = 'CSC de '.self::environmentLabel($this->environment).' (o CSC salvo é o de '.self::environmentLabel($this->csc_environment).'; a SEFAZ dá um para cada ambiente)';
        }

        if (! $this->hasCertificate()) {
            $missing[] = 'Certificado digital A1 e senha';
        } elseif ($this->certificateExpired()) {
            $missing[] = 'Certificado digital vencido em '.$this->certificate_valid_until->format('d/m/Y');
        } elseif ($this->cnpj && $this->certificate_cnpj && substr($this->certificate_cnpj, 0, 8) !== substr($this->cnpj, 0, 8)) {
            $missing[] = 'O certificado é de outro CNPJ ('.$this->certificate_cnpj.')';
        }

        return $missing;
    }

    public static function environmentLabel(?int $environment): string
    {
        return $environment === self::ENV_PRODUCTION ? 'produção' : 'homologação';
    }

    public function isReady(): bool
    {
        return $this->missingRequirements() === [];
    }

    /** Pode emitir agora: ativado pelo lojista e com tudo preenchido. */
    public function canIssue(): bool
    {
        return $this->nfce_enabled && $this->isReady();
    }
}
