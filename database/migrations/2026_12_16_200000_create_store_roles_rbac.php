<?php

use App\Support\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * RBAC por loja: perfis (store_roles) com permissões (store_role_permissions,
     * catálogo em App\Support\Permission) e o perfil de cada usuário em cada
     * loja (companies_users.store_role_id).
     *
     * Toda loja existente recebe os perfis padrão, e quem já estava nela vira
     * Dono — ninguém perde acesso com a mudança.
     */
    public function up(): void
    {
        Schema::create('store_roles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('company_id')->constrained()->onDelete('cascade');
            // Chave dos perfis padrão (owner, manager, cashier, stock); nula nos criados pela loja.
            $table->string('key', 30)->nullable();
            $table->string('name', 60);
            $table->string('description', 255)->nullable();
            $table->boolean('is_owner')->default(false);
            $table->timestamps();

            $table->unique(['company_id', 'name']);
            $table->index(['company_id', 'key']);
        });

        Schema::create('store_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_role_id')->constrained()->onDelete('cascade');
            $table->string('permission', 60);

            $table->unique(['store_role_id', 'permission']);
        });

        Schema::table('companies_users', function (Blueprint $table) {
            $table->foreignId('store_role_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            // Senha numérica (com hash) para autorizar no caixa o que outro usuário não pode.
            $table->string('pos_pin')->nullable()->after('store_role_id');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('cancelled_by_user_id')->nullable()->after('cancellation_reason')->constrained('users')->nullOnDelete();
            $table->foreignId('cancel_authorized_by_user_id')->nullable()->after('cancelled_by_user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('discount_authorized_by_user_id')->nullable()->after('cancel_authorized_by_user_id')->constrained('users')->nullOnDelete();
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('authorized_by_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });

        $now = now();

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $ownerId = null;

            foreach (Permission::defaultRoles() as $key => $role) {
                $roleId = DB::table('store_roles')->insertGetId([
                    'uuid' => (string) Str::uuid(),
                    'company_id' => $companyId,
                    'key' => $key,
                    'name' => $role['name'],
                    'description' => $role['description'],
                    'is_owner' => $role['owner'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                DB::table('store_role_permissions')->insert(array_map(
                    fn ($permission) => ['store_role_id' => $roleId, 'permission' => $permission],
                    $role['permissions'],
                ));

                if ($role['owner']) {
                    $ownerId = $roleId;
                }
            }

            DB::table('companies_users')->where('company_id', $companyId)->update(['store_role_id' => $ownerId]);
        }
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
            $table->dropColumn('pos_pin');
        });

        Schema::dropIfExists('store_role_permissions');
        Schema::dropIfExists('store_roles');
    }
};
