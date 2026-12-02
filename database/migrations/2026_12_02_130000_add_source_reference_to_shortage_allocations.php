<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('cashier_reconciliation_allocations', 'source_reference')) {
            Schema::table('cashier_reconciliation_allocations', function (Blueprint $table) {
                $table->uuid('source_reference')->nullable()->after('allocated_amount');
            });
        }

        DB::table('cashier_reconciliation_allocations')
            ->whereNull('source_reference')
            ->orderBy('id')
            ->pluck('id')
            ->each(function ($id): void {
                DB::table('cashier_reconciliation_allocations')
                    ->where('id', $id)
                    ->update(['source_reference' => (string) Str::uuid()]);
            });

        Schema::table('cashier_reconciliation_allocations', function (Blueprint $table) {
            $table->unique('source_reference', 'cv_alloc_source_reference_unique');
        });
    }

    public function down(): void
    {
        Schema::table('cashier_reconciliation_allocations', function (Blueprint $table) {
            $table->dropUnique('cv_alloc_source_reference_unique');
            $table->dropColumn('source_reference');
        });
    }
};
