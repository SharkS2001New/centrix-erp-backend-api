<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_methods')) {
            return;
        }

        $method = [
            'method_name' => 'Legacy import',
            'method_code' => 'LEGACY',
            'requires_reference' => false,
            'is_active' => false,
        ];

        if (! Schema::hasColumn('payment_methods', 'organization_id')) {
            DB::table('payment_methods')->insertOrIgnore($method);

            return;
        }

        foreach (DB::table('organizations')->pluck('id') as $organizationId) {
            DB::table('payment_methods')->insertOrIgnore([
                ...$method,
                'organization_id' => (int) $organizationId,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_methods')) {
            return;
        }

        $methods = DB::table('payment_methods')
            ->where('method_code', 'LEGACY')
            ->where('method_name', 'Legacy import');
        $methodIds = (clone $methods)->pluck('id');
        if ($methodIds->isEmpty()) {
            return;
        }

        if (Schema::hasTable('customer_invoice_payments')
            && DB::table('customer_invoice_payments')->whereIn('payment_method_id', $methodIds)->exists()) {
            return;
        }

        if (Schema::hasTable('sale_payments')
            && DB::table('sale_payments')->whereIn('payment_method_id', $methodIds)->exists()) {
            return;
        }

        $methods->delete();
    }
};
