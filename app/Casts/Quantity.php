<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Quantidade de estoque/venda: inteiro para produto por unidade (3) e
 * decimal com até 3 casas para produto por peso (0.532). Assim o que já
 * tratava quantidade como inteiro continua igual.
 */
class Quantity implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): int|float|null
    {
        if ($value === null) {
            return null;
        }

        $number = round((float) $value, 3);

        return fmod($number, 1.0) === 0.0 ? (int) $number : $number;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        return $value === null || $value === '' ? $value : round((float) $value, 3);
    }
}
