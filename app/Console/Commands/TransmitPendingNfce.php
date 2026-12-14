<?php

namespace App\Console\Commands;

use App\Services\Fiscal\NfceService;
use Illuminate\Console\Command;

/**
 * Transmite as NFC-e emitidas em contingência (sem internet/SEFAZ).
 * Agendado a cada 5 minutos; a SEFAZ exige a transmissão em até 24 horas.
 */
class TransmitPendingNfce extends Command
{
    protected $signature = 'fiscal:transmit-pending';

    protected $description = 'Transmite à SEFAZ as NFC-e emitidas em contingência';

    public function handle(NfceService $nfce): int
    {
        $authorized = $nfce->transmitPending();
        $this->info("NFC-e autorizadas: {$authorized}");

        return self::SUCCESS;
    }
}
