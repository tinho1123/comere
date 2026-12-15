<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Entrada de mercadoria pelo XML da NF-e do fornecedor (#96).
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('document_number', 14)->nullable()->after('name'); // CNPJ só com números
            $table->unique(['company_id', 'document_number'], 'uniq_suppliers_company_document');
        });

        Schema::create('purchase_invoices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('access_key', 44);
            $table->string('number', 20);
            $table->string('series', 5)->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->string('issuer_document', 14);
            $table->string('issuer_name');
            $table->decimal('products_amount', 12, 2)->default(0);
            $table->decimal('total_amount', 12, 2)->default(0);
            $table->string('status', 20)->default('draft'); // draft, confirmed
            $table->string('cost_method', 20)->default('last'); // last, average
            $table->timestamp('confirmed_at')->nullable();
            $table->string('xml_path')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'access_key'], 'uniq_purchase_invoices_company_key');
        });

        Schema::create('purchase_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('purchase_invoice_id')->constrained()->onDelete('cascade');
            $table->unsignedSmallInteger('item_number');
            $table->string('supplier_code', 60)->nullable();
            $table->string('ean', 14)->nullable();
            $table->string('ean_unit', 14)->nullable();
            $table->string('description');
            $table->string('ncm', 8)->nullable();
            $table->string('cfop', 4)->nullable();
            $table->string('unit', 6)->nullable();
            $table->decimal('quantity', 14, 4);
            $table->decimal('unit_price', 14, 4);
            $table->decimal('total_cost', 12, 2); // produto − desconto + frete, seguro, outras, IPI e ST
            $table->string('action', 10)->default('create'); // link, create, ignore
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('units_per_package')->default(1);
            $table->decimal('sale_price', 10, 2)->nullable(); // para produto novo
            $table->string('match_source', 20)->nullable(); // memory, ean, ean_unit
            $table->timestamps();
        });

        // Lembra como o código do produto de cada fornecedor foi vinculado,
        // para a próxima nota já vir resolvida.
        Schema::create('supplier_product_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('supplier_id')->constrained()->onDelete('cascade');
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->string('supplier_code', 60);
            $table->unsignedInteger('units_per_package')->default(1);
            $table->timestamps();

            $table->unique(['supplier_id', 'supplier_code'], 'uniq_supplier_product_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_product_links');
        Schema::dropIfExists('purchase_invoice_items');
        Schema::dropIfExists('purchase_invoices');

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropUnique('uniq_suppliers_company_document');
            $table->dropColumn('document_number');
        });
    }
};
