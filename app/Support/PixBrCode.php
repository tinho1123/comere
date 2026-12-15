<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * "Pix copia e cola" (BR Code, padrão EMV do Banco Central) com valor fixo.
 *
 * É o QR estático com valor: funciona com qualquer banco, sem contrato nem
 * taxa de PSP. A confirmação é feita pelo operador (o Pix cai na conta da
 * loja). O QR dinâmico com baixa automática depende de um PSP (#95).
 */
class PixBrCode
{
    public const TYPE_CPF = 'cpf';

    public const TYPE_CNPJ = 'cnpj';

    public const TYPE_PHONE = 'phone';

    public const TYPE_EMAIL = 'email';

    public const TYPE_RANDOM = 'random';

    /**
     * Normaliza a chave como o DICT espera. CPF e CNPJ só com números
     * (com dígito conferido), telefone em +55DDNNNNNNNNN, e-mail em
     * minúsculas e chave aleatória (EVP) em UUID minúsculo.
     *
     * @return array{type: string, key: string}|null
     */
    public static function normalizeKey(?string $raw): ?array
    {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return null;
        }

        if (Str::isUuid($raw)) {
            return ['type' => self::TYPE_RANDOM, 'key' => strtolower($raw)];
        }

        if (filter_var($raw, FILTER_VALIDATE_EMAIL) && strlen($raw) <= 77) {
            return ['type' => self::TYPE_EMAIL, 'key' => strtolower($raw)];
        }

        $digits = preg_replace('/\D/', '', $raw);

        // Telefone: com +55 ou escrito com parênteses, ex. (22) 99876-5432.
        if (str_starts_with($raw, '+') || str_contains($raw, '(')) {
            $digits = str_starts_with($raw, '+') ? $digits : '55'.$digits;

            return preg_match('/^55\d{10,11}$/', $digits) ? ['type' => self::TYPE_PHONE, 'key' => '+'.$digits] : null;
        }

        if (strlen($digits) === 11 && self::validCpf($digits)) {
            return ['type' => self::TYPE_CPF, 'key' => $digits];
        }

        if (strlen($digits) === 14 && self::validCnpj($digits)) {
            return ['type' => self::TYPE_CNPJ, 'key' => $digits];
        }

        // Celular só com números (que não é um CPF válido).
        if (preg_match('/^\d{10,11}$/', $digits)) {
            return ['type' => self::TYPE_PHONE, 'key' => '+55'.$digits];
        }

        return null;
    }

    /**
     * @param  string  $txid  identificador da venda (até 25 letras/números)
     */
    public static function payload(string $key, string $name, string $city, float $amount, string $txid = '***'): string
    {
        $account = self::field('00', 'br.gov.bcb.pix').self::field('01', $key);
        $txid = preg_replace('/[^A-Za-z0-9]/', '', $txid) ?: '***';

        $payload = self::field('00', '01')
            .self::field('26', $account)
            .self::field('52', '0000')
            .self::field('53', '986')
            .self::field('54', number_format(round($amount, 2), 2, '.', ''))
            .self::field('58', 'BR')
            .self::field('59', self::clean($name, 25))
            .self::field('60', self::clean($city, 15))
            .self::field('62', self::field('05', substr($txid, 0, 25)))
            .'6304';

        return $payload.self::crc16($payload);
    }

    /** Lê o valor, a chave e o txid de um copia e cola (testes e conferência). */
    public static function parse(string $payload): array
    {
        $fields = self::tlv($payload);

        return [
            'key' => self::tlv($fields['26'] ?? '')['01'] ?? null,
            'amount' => isset($fields['54']) ? (float) $fields['54'] : null,
            'name' => $fields['59'] ?? null,
            'city' => $fields['60'] ?? null,
            'txid' => self::tlv($fields['62'] ?? '')['05'] ?? null,
            'crc_ok' => isset($fields['63']) && strlen($payload) > 4 && self::crc16(substr($payload, 0, -4)) === $fields['63'],
        ];
    }

    /** @return array<string, string> */
    private static function tlv(string $data): array
    {
        $fields = [];
        $i = 0;

        while ($i + 4 <= strlen($data)) {
            $len = (int) substr($data, $i + 2, 2);
            $fields[substr($data, $i, 2)] = substr($data, $i + 4, $len);
            $i += 4 + $len;
        }

        return $fields;
    }

    public static function crc16(string $data): string
    {
        $crc = 0xFFFF;

        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]) << 8;

            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) : ($crc << 1);
                $crc &= 0xFFFF;
            }
        }

        return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
    }

    private static function field(string $id, string $value): string
    {
        return $id.str_pad((string) strlen($value), 2, '0', STR_PAD_LEFT).$value;
    }

    /** Nome e cidade: sem acento, maiúsculas, no tamanho do padrão. */
    private static function clean(string $value, int $max): string
    {
        $ascii = strtoupper(Str::ascii(trim($value)));
        $ascii = preg_replace('/[^A-Z0-9 .\-]/', '', $ascii);

        return trim(substr(trim(preg_replace('/\s+/', ' ', $ascii)), 0, $max)) ?: 'NA';
    }

    private static function validCpf(string $cpf): bool
    {
        if (preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $cpf[$i] * (($t + 1) - $i);
            }
            if ((int) $cpf[$t] !== ((10 * $sum) % 11) % 10) {
                return false;
            }
        }

        return true;
    }

    private static function validCnpj(string $cnpj): bool
    {
        if (preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        foreach ([12, 13] as $len) {
            $weights = $len === 12 ? [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2] : [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
            $sum = 0;
            for ($i = 0; $i < $len; $i++) {
                $sum += (int) $cnpj[$i] * $weights[$i];
            }
            $dv = $sum % 11 < 2 ? 0 : 11 - ($sum % 11);
            if ((int) $cnpj[$len] !== $dv) {
                return false;
            }
        }

        return true;
    }
}
