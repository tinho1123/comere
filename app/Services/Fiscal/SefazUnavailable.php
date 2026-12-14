<?php

namespace App\Services\Fiscal;

use RuntimeException;

/** Sem resposta da SEFAZ (internet fora, timeout, serviço paralisado). */
class SefazUnavailable extends RuntimeException {}
