<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sangria (retirada de dinheiro da gaveta) e suprimento (reforço de
     * troco) durante o turno de caixa.
     */
    public function up(): void
    {
        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('cash_register_session_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            $table->decimal('amount', 10, 2);
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'cash_register_session_id'], 'idx_cash_movements_session');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
    }
};
