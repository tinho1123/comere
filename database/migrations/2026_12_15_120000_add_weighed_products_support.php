<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Produtos vendidos por peso (hortifruti, frios, açougue, padaria):
     * unidade KG, código de balança (PLU) e quantidades com 3 casas.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('quantity', 14, 3)->default(0)->change();
            $table->string('unit_type', 2)->default('un')->after('quantity'); // un | kg
            $table->unsignedInteger('scale_code')->nullable()->after('unit_type');
            $table->unique(['company_id', 'scale_code']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->change();
        });

        Schema::table('favored_transactions', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->default(1)->change();
        });

        Schema::table('stock_losses', function (Blueprint $table) {
            $table->decimal('quantity', 12, 3)->change();
        });
    }

    public function down(): void
    {
        Schema::table('stock_losses', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->change();
        });

        Schema::table('favored_transactions', function (Blueprint $table) {
            $table->integer('quantity')->default(1)->change();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->integer('quantity')->change();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'scale_code']);
            $table->dropColumn(['unit_type', 'scale_code']);
            $table->unsignedBigInteger('quantity')->change();
        });
    }
};
