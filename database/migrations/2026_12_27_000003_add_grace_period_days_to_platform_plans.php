<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('platform_plans') && ! Schema::hasColumn('platform_plans', 'grace_period_days')) {
            Schema::table('platform_plans', function (Blueprint $table) {
                $table->unsignedTinyInteger('grace_period_days')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('platform_plans') && Schema::hasColumn('platform_plans', 'grace_period_days')) {
            Schema::table('platform_plans', function (Blueprint $table) {
                $table->dropColumn('grace_period_days');
            });
        }
    }
};
