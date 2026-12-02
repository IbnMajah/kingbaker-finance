<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('hr_cashiers', 'role')) {
            Schema::table('hr_cashiers', function (Blueprint $table) {
                $table->string('role', 50)->default('cashier')->index();
            });
        }

        // A failed run can leave the table without its foreign keys.
        // MySQL limits identifier names to 64 characters, so the default
        // constraint names for this table are too long.
        if (Schema::hasTable('cashier_reconciliation_allocations')) {
            Schema::drop('cashier_reconciliation_allocations');
        }

        Schema::create('cashier_reconciliation_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cashier_reconciliation_id');
            $table->unsignedBigInteger('hr_cashier_id');
            $table->string('cashier_employee_id', 50);
            $table->string('cashier_name');
            $table->decimal('allocated_amount', 14, 2);
            $table->timestamps();

            $table->unique(
                ['cashier_reconciliation_id', 'hr_cashier_id'],
                'cv_alloc_reconciliation_cashier_unique'
            );
            $table->foreign('cashier_reconciliation_id', 'cv_alloc_reconciliation_fk')
                ->references('id')->on('cashier_reconciliations')->cascadeOnDelete();
            $table->foreign('hr_cashier_id', 'cv_alloc_cashier_fk')
                ->references('id')->on('hr_cashiers')->restrictOnDelete();
        });

        $role = DB::table('roles')->where('name', 'accountant')->first();
        $permission = DB::table('permissions')->where('name', 'approve_cashier_variances')->first();

        if ($role && $permission) {
            $alreadyGranted = DB::table('permission_role')
                ->where('permission_id', $permission->id)
                ->where('role_id', $role->id)
                ->exists();

            if (! $alreadyGranted) {
                DB::table('permission_role')->insert([
                    'permission_id' => $permission->id,
                    'role_id' => $role->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('roles')->where('id', $role->id)->update([
                'description' => 'Limited access to finance module, including approval of cash shortages entered by another user',
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cashier_reconciliation_allocations');

        Schema::table('hr_cashiers', function (Blueprint $table) {
            $table->dropIndex(['role']);
            $table->dropColumn('role');
        });
    }
};
