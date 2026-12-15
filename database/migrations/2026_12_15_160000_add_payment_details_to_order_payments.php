<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Dados para conciliar cartão (bandeira, NSU, autorização) e Pix (txid). */
    public function up(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->string('card_brand', 20)->nullable()->after('amount');
            $table->string('nsu', 120)->nullable()->after('card_brand');
            $table->string('authorization_code', 120)->nullable()->after('nsu');
            $table->string('pix_txid', 35)->nullable()->after('authorization_code');
        });
    }

    public function down(): void
    {
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropColumn(['card_brand', 'nsu', 'authorization_code', 'pix_txid']);
        });
    }
};
