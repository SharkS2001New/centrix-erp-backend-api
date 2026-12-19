<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_laborers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('organization_id');
            $table->string('full_name', 150);
            $table->string('phone', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'is_active']);
        });

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'service_laborer_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->unsignedBigInteger('service_laborer_id')->nullable()->index();
                });
            }
        }

        if (Schema::hasTable('sale_items') && ! Schema::hasColumn('sale_items', 'service_laborer_name')) {
            Schema::table('sale_items', function (Blueprint $table): void {
                $table->string('service_laborer_name', 150)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sale_items') && Schema::hasColumn('sale_items', 'service_laborer_name')) {
            Schema::table('sale_items', function (Blueprint $table): void {
                $table->dropColumn('service_laborer_name');
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'service_laborer_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropIndex(['service_laborer_id']);
                    $table->dropColumn('service_laborer_id');
                });
            }
        }

        Schema::dropIfExists('service_laborers');
    }
};
