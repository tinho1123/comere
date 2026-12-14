<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * NFC-e (modelo 65) emitida pelo PDV (#94).
     */
    public function up(): void
    {
        // Configuração fiscal da loja. Certificado, senha e CSC ficam
        // criptografados (cast "encrypted" no model).
        Schema::create('company_fiscal_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->onDelete('cascade');
            $table->boolean('nfce_enabled')->default(false);
            $table->unsignedTinyInteger('environment')->default(2); // 1 produção, 2 homologação
            $table->string('cnpj', 14)->nullable();
            $table->string('state_registration', 20)->nullable(); // inscrição estadual
            $table->string('legal_name')->nullable(); // razão social
            $table->string('trade_name')->nullable(); // nome fantasia
            $table->unsignedTinyInteger('tax_regime')->default(1); // CRT: 1 Simples, 2 Simples excesso, 3 Normal, 4 MEI
            $table->string('street')->nullable();
            $table->string('number', 20)->nullable();
            $table->string('complement')->nullable();
            $table->string('district')->nullable();
            $table->string('city')->nullable();
            $table->string('city_ibge_code', 7)->nullable();
            $table->string('state', 2)->nullable();
            $table->string('zip', 8)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('csc_id', 10)->nullable();
            $table->text('csc')->nullable();
            $table->longText('certificate')->nullable(); // .pfx em base64, criptografado
            $table->text('certificate_password')->nullable();
            $table->string('certificate_cnpj', 14)->nullable();
            $table->string('certificate_holder')->nullable();
            $table->timestamp('certificate_valid_until')->nullable();
            $table->unsignedSmallInteger('nfce_series')->default(1);
            $table->unsignedInteger('nfce_next_number')->default(1);
            $table->string('default_cfop', 4)->default('5102');
            $table->string('default_csosn', 3)->default('102');
            $table->string('default_cst', 2)->default('00');
            $table->decimal('default_icms_rate', 5, 2)->default(0);
            $table->unsignedSmallInteger('cancel_window_minutes')->default(30); // RJ: 30 minutos
            $table->timestamps();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->string('ncm', 8)->nullable()->after('barcode');
            $table->string('cest', 7)->nullable()->after('ncm');
            $table->string('cfop', 4)->nullable()->after('cest'); // vazio = padrão da loja
            $table->string('tax_code', 3)->nullable()->after('cfop'); // CSOSN ou CST; vazio = padrão
            $table->decimal('icms_rate', 5, 2)->nullable()->after('tax_code');
            $table->unsignedTinyInteger('origin')->default(0)->after('icms_rate'); // 0 nacional
        });

        Schema::create('fiscal_documents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model', 2)->default('65');
            $table->unsignedTinyInteger('environment');
            $table->unsignedSmallInteger('series');
            $table->unsignedInteger('number');
            $table->string('access_key', 44)->nullable();
            // pending: na fila · authorized · contingency: emitida offline, falta transmitir
            // rejected: SEFAZ recusou · cancelled
            $table->string('status', 20)->default('pending');
            $table->boolean('contingency')->default(false);
            $table->string('protocol', 20)->nullable();
            $table->string('status_code', 5)->nullable();
            $table->string('status_message', 500)->nullable();
            $table->longText('xml')->nullable();
            $table->text('qr_code_url')->nullable();
            $table->string('consult_url')->nullable();
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('authorized_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_protocol', 20)->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->longText('cancel_xml')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'model', 'environment', 'series', 'number'], 'uniq_fiscal_documents_number');
            $table->index(['company_id', 'status'], 'idx_fiscal_documents_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_documents');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['ncm', 'cest', 'cfop', 'tax_code', 'icms_rate', 'origin']);
        });

        Schema::dropIfExists('company_fiscal_settings');
    }
};
