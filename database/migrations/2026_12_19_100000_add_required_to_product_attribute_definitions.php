<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_attribute_definitions')
            && ! Schema::hasColumn('product_attribute_definitions', 'is_required')) {
            Schema::table('product_attribute_definitions', function (Blueprint $table): void {
                $table->boolean('is_required')->default(false)->after('enabled');
            });
        }
    }

    public function down(): void
    {
        // Retain the additive setting on rollback to avoid losing configuration.
    }
};
