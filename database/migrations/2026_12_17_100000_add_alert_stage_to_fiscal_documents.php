<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Até que ponto a loja já foi avisada sobre uma NFC-e com problema
     * (App\Services\Fiscal\FiscalAlerts): 0 nada, 1 atenção, 2 perto do
     * prazo de 24 h, 3 prazo vencido. Assim cada aviso sai uma vez só.
     */
    public function up(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->unsignedTinyInteger('alert_stage')->default(0)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->dropColumn('alert_stage');
        });
    }
};
