<?php

namespace App\Console\Commands;

use App\Services\Fiscal\IncomingNfeService;
use Illuminate\Console\Command;

/**
 * Notas de compra na SEFAZ: busca o XML das notas pedidas pelo DANFE que
 * ainda não tinham sido liberadas e, de hora em hora, as notas novas
 * emitidas contra o CNPJ de cada loja.
 */
class FetchIncomingNfe extends Command
{
    protected $signature = 'fiscal:fetch-incoming';

    protected $description = 'Busca na SEFAZ as NF-e de compra pendentes e as notas novas de cada loja';

    public function handle(IncomingNfeService $service): int
    {
        $imported = $service->retryPending();
        $service->syncDue();

        $this->info("Notas importadas para conferência: {$imported}");

        return self::SUCCESS;
    }
}
