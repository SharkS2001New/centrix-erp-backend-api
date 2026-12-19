<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'is_service')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->boolean('is_service')->default(false)->after('sell_by_amount');
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'service_laborer_employee_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->unsignedInteger('service_laborer_employee_id')->nullable();
                });
            }
        }

        if (! Schema::hasTable('product_service_components')) {
            Schema::create('product_service_components', function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedInteger('organization_id');
                $table->string('service_product_code', 200);
                $table->string('component_product_code', 200);
                $table->decimal('quantity', 18, 4);
                $table->timestamps();
                $table->unique(
                    ['organization_id', 'service_product_code', 'component_product_code'],
                    'uq_service_component_products',
                );
                $table->index(['organization_id', 'service_product_code'], 'idx_service_components_service');
                $table->index(['organization_id', 'component_product_code'], 'idx_service_components_component');
            });
        }
    }

    public function down(): void
    {
        // Additive service-sales columns/tables are retained on rollback to avoid
        // data loss and preserve backward compatibility with already-created carts/sales.
    }
};
