<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_register_sessions', function (Blueprint $table) {
            $table->decimal('supplies_amount', 10, 2)->default(0)->after('opening_amount');
            $table->decimal('withdrawals_amount', 10, 2)->default(0)->after('supplies_amount');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->string('cancellation_reason', 255)->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('cancellation_reason');
        });

        Schema::table('cash_register_sessions', function (Blueprint $table) {
            $table->dropColumn(['supplies_amount', 'withdrawals_amount']);
        });
    }
};
