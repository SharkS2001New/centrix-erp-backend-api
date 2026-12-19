<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('expenses') && ! Schema::hasColumn('expenses', 'service_inventory_cost')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->decimal('service_inventory_cost', 12, 2)->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'service_inventory_cost')) {
            Schema::table('expenses', function (Blueprint $table): void {
                $table->dropColumn('service_inventory_cost');
            });
        }
    }
};
