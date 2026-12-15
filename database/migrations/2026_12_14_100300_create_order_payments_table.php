<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Formas de pagamento de uma venda do PDV. Uma venda pode ser paga em
     * mais de uma forma (ex.: parte no dinheiro, parte no Pix). O valor é o
     * efetivamente aplicado na venda — no dinheiro, já descontado o troco.
     */
    public function up(): void
    {
        Schema::create('order_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('order_id')->constrained()->onDelete('cascade');
            $table->string('method', 20);
            $table->decimal('amount', 10, 2);
            $table->timestamps();

            $table->index(['company_id', 'method'], 'idx_order_payments_company_method');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payments');
    }
};
