<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Notas de compra (NF-e modelo 55) emitidas contra o CNPJ da loja,
        // buscadas na SEFAZ (Distribuição DF-e) pela chave do DANFE ou pela
        // sincronização periódica.
        Schema::create('incoming_nfes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('access_key', 44);
            $table->unsignedBigInteger('nsu')->nullable();
            $table->string('source', 10)->default('barcode'); // barcode | sync
            $table->string('status', 20)->default('summary'); // summary | pending | available | imported | unavailable | cancelled
            $table->string('issuer_document', 14)->nullable();
            $table->string('issuer_name')->nullable();
            $table->unsignedInteger('number')->nullable();
            $table->unsignedSmallInteger('series')->nullable();
            $table->dateTime('issued_at')->nullable();
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->longText('xml')->nullable();
            $table->dateTime('manifested_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->string('message')->nullable();
            $table->foreignId('purchase_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'access_key']);
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::table('company_fiscal_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('dfe_last_nsu')->default(0);
            $table->dateTime('dfe_next_sync_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('company_fiscal_settings', function (Blueprint $table) {
            $table->dropColumn(['dfe_last_nsu', 'dfe_next_sync_at']);
        });

        Schema::dropIfExists('incoming_nfes');
    }
};
