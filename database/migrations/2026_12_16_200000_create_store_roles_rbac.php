<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * RBAC por loja.
     *
     * - store_roles: perfis que a própria loja cria (nenhum vem pronto).
     * - store_role_permissions: o que cada perfil acessa — telas do painel e
     *   ações do caixa (catálogo em App\Support\Permission).
     * - companies_users.store_role_id: o perfil de cada funcionário na loja.
     * - companies_users.is_owner: dono da loja, acesso a tudo. Quem já estava
     *   em alguma loja vira dono dela — ninguém perde acesso com a mudança.
     * - companies_users.pos_pin: senha numérica (com hash) para autorizar no
     *   caixa o que outra pessoa não pode fazer.
     */
    public function up(): void
    {
        Schema::create('store_roles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            $table->string('name', 60);
            $table->string('description', 255)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'name']);
        });

        Schema::create('store_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_role_id')->constrained()->onDelete('cascade');
            $table->string('permission', 80);

            $table->unique(['store_role_id', 'permission']);
        });

        Schema::table('companies_users', function (Blueprint $table) {
            $table->boolean('is_owner')->default(false)->after('user_id');
            $table->foreignId('store_role_id')->nullable()->after('is_owner')->constrained()->nullOnDelete();
            $table->string('pos_pin')->nullable()->after('store_role_id');
        });

        DB::table('companies_users')->update(['is_owner' => true]);

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('cancelled_by_user_id')->nullable()->after('cancellation_reason')->constrained('users')->nullOnDelete();
            $table->foreignId('cancel_authorized_by_user_id')->nullable()->after('cancelled_by_user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('discount_authorized_by_user_id')->nullable()->after('cancel_authorized_by_user_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('authorized_by_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('authorized_by_user_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('discount_authorized_by_user_id');
            $table->dropConstrainedForeignId('cancel_authorized_by_user_id');
            $table->dropConstrainedForeignId('cancelled_by_user_id');
        });

        Schema::table('companies_users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('store_role_id');
            $table->dropColumn(['is_owner', 'pos_pin']);
        });

        Schema::dropIfExists('store_role_permissions');
        Schema::dropIfExists('store_roles');
    }
};
