<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_laborer_payouts')
            || Schema::hasColumn('service_laborer_payouts', 'payment_method_name')
        ) {
            return;
        }

        Schema::table('service_laborer_payouts', function (Blueprint $table): void {
            $table->string('payment_method_name', 100)->nullable();
        });

        if (Schema::hasTable('payment_methods') && Schema::hasColumn('payment_methods', 'method_name')) {
            DB::table('service_laborer_payouts')
                ->whereNull('payment_method_name')
                ->update([
                    'payment_method_name' => DB::raw(
                        '(SELECT method_name FROM payment_methods WHERE payment_methods.id = service_laborer_payouts.payment_method_id AND payment_methods.organization_id = service_laborer_payouts.organization_id)',
                    ),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_laborer_payouts')
            && Schema::hasColumn('service_laborer_payouts', 'payment_method_name')
        ) {
            Schema::table('service_laborer_payouts', function (Blueprint $table): void {
                $table->dropColumn('payment_method_name');
            });
        }
    }
};
