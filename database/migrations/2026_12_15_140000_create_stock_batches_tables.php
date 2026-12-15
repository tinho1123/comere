<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lotes com validade (#97). O estoque total continua em products.quantity;
     * os lotes detalham de onde ele veio e quando vence, e a venda baixa do
     * que vence primeiro (FEFO).
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('tracks_expiry')->default(false)->after('scale_code');
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->foreignId('purchase_invoice_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('batch_code', 40)->nullable();
            $table->date('expires_at')->nullable();
            $table->decimal('quantity_initial', 14, 3);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_cost', 12, 4)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'product_id', 'expires_at']);
            $table->index(['company_id', 'expires_at']);
        });

        // De qual lote saiu cada venda/perda, para devolver ao lote certo no cancelamento.
        Schema::create('stock_batch_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('stock_batch_id')->constrained()->onDelete('cascade');
            $table->foreignId('order_item_id')->nullable()->constrained()->onDelete('cascade');
            $table->foreignId('stock_loss_id')->nullable()->constrained()->onDelete('cascade');
            $table->decimal('quantity', 14, 3);
            $table->timestamps();
        });

        Schema::table('stock_losses', function (Blueprint $table) {
            $table->foreignId('stock_batch_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
        });

        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $table->string('batch_code', 40)->nullable();
            $table->date('expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_invoice_items', function (Blueprint $table) {
            $table->dropColumn(['batch_code', 'expires_at']);
        });

        Schema::table('stock_losses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_batch_id');
        });

        Schema::dropIfExists('stock_batch_movements');
        Schema::dropIfExists('stock_batches');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('tracks_expiry');
        });
    }
};
