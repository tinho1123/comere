<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A SEFAZ dá um CSC para homologação e outro para produção. Guardar de
     * qual ambiente é o CSC salvo permite avisar, ao trocar de ambiente,
     * que o CSC também precisa ser trocado (senão toda nota é recusada).
     * Fica nulo nos cadastros antigos: sem saber, não bloqueia.
     */
    public function up(): void
    {
        Schema::table('company_fiscal_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('csc_environment')->nullable()->after('csc');
        });
    }

    public function down(): void
    {
        Schema::table('company_fiscal_settings', function (Blueprint $table) {
            $table->dropColumn('csc_environment');
        });
    }
};
