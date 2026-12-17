<?php

namespace App\Console\Commands;

use App\Services\Fiscal\FiscalAlerts;
use Illuminate\Console\Command;

/**
 * Avisa por push as lojas com NFC-e parada, perto do prazo de 24 h da SEFAZ,
 * vencida ou rejeitada. Agendado a cada 15 minutos; cada aviso sai uma vez.
 */
class AlertFiscalProblems extends Command
{
    protected $signature = 'fiscal:alert';

    protected $description = 'Avisa as lojas das NFC-e que precisam de atenção';

    public function handle(FiscalAlerts $alerts): int
    {
        $this->info('Lojas avisadas: '.$alerts->notifyAll());

        return self::SUCCESS;
    }
}
