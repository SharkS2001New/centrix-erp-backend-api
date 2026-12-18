<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('spa_appointments') && ! Schema::hasColumn('spa_appointments', 'customer_num')) {
            Schema::table('spa_appointments', function (Blueprint $table) {
                $table->unsignedBigInteger('customer_num')->nullable()->after('customer_phone');
                $table->index(['organization_id', 'customer_num'], 'spa_appt_org_customer');
            });
        }

        if (Schema::hasTable('spa_queue_entries') && ! Schema::hasColumn('spa_queue_entries', 'customer_num')) {
            Schema::table('spa_queue_entries', function (Blueprint $table) {
                $table->unsignedBigInteger('customer_num')->nullable()->after('customer_phone');
                $table->index(['organization_id', 'customer_num'], 'spa_queue_org_customer');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('spa_queue_entries') && Schema::hasColumn('spa_queue_entries', 'customer_num')) {
            Schema::table('spa_queue_entries', function (Blueprint $table) {
                $table->dropIndex('spa_queue_org_customer');
                $table->dropColumn('customer_num');
            });
        }

        if (Schema::hasTable('spa_appointments') && Schema::hasColumn('spa_appointments', 'customer_num')) {
            Schema::table('spa_appointments', function (Blueprint $table) {
                $table->dropIndex('spa_appt_org_customer');
                $table->dropColumn('customer_num');
            });
        }
    }
};
