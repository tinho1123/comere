<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_register_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('open');
            $table->decimal('opening_amount', 10, 2)->default(0);
            $table->decimal('supplies_amount', 10, 2)->default(0);
            $table->decimal('withdrawals_amount', 10, 2)->default(0);
            $table->decimal('expected_cash_amount', 10, 2)->nullable();
            $table->decimal('counted_cash_amount', 10, 2)->nullable();
            $table->decimal('difference_amount', 10, 2)->nullable();
            $table->json('totals_by_payment_method')->nullable();
            $table->unsignedInteger('sales_count')->default(0);
            $table->text('closing_notes')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'idx_cash_registers_company_status');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('cash_register_session_id')->nullable()->after('company_id')
                ->constrained('cash_register_sessions')->nullOnDelete();
            $table->decimal('received_amount', 10, 2)->nullable()->after('total_amount');
            $table->decimal('change_amount', 10, 2)->nullable()->after('received_amount');
            $table->string('cancellation_reason', 255)->nullable()->after('cancelled_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cash_register_session_id');
            $table->dropColumn(['received_amount', 'change_amount', 'cancellation_reason']);
        });

        Schema::dropIfExists('cash_register_sessions');
    }
};
