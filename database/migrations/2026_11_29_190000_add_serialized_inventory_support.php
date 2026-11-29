<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'track_imei')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('track_imei')->default(false)->after('manage_stock');
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'serial_unit_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unsignedBigInteger('serial_unit_id')->nullable()->index();
                });
            }
        }

        if (! Schema::hasTable('serialized_inventory_units')) {
            Schema::create('serialized_inventory_units', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->string('product_code', 100);
                $table->unsignedBigInteger('branch_id');
                $table->string('stock_location', 16);
                $table->string('status', 20)->default('available');
                $table->unsignedBigInteger('assigned_user_id')->nullable();
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->unsignedBigInteger('sale_item_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(
                    ['organization_id', 'product_code', 'branch_id', 'stock_location', 'status'],
                    'serial_units_stock_lookup_idx',
                );
                $table->index(
                    ['organization_id', 'assigned_user_id', 'status'],
                    'serial_units_rep_lookup_idx',
                );
                $table->index(['sale_id', 'status'], 'serial_units_sale_status_idx');
            });
        }

        if (! Schema::hasTable('serialized_inventory_identifiers')) {
            Schema::create('serialized_inventory_identifiers', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('unit_id');
                $table->unsignedTinyInteger('slot');
                $table->string('imei', 16);
                $table->char('normalized_imei', 15);
                $table->timestamp('created_at')->useCurrent();

                $table->unique(
                    ['organization_id', 'normalized_imei'],
                    'serial_identifiers_org_imei_unique',
                );
                $table->unique(['unit_id', 'slot'], 'serial_identifiers_unit_slot_unique');
                $table->index(['organization_id', 'unit_id'], 'serial_identifiers_unit_idx');
            });
        }

        if (! Schema::hasTable('serialized_inventory_movements')) {
            Schema::create('serialized_inventory_movements', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('unit_id');
                $table->string('movement_type', 32);
                $table->unsignedBigInteger('from_branch_id')->nullable();
                $table->unsignedBigInteger('to_branch_id')->nullable();
                $table->string('from_location', 16)->nullable();
                $table->string('to_location', 16)->nullable();
                $table->unsignedBigInteger('from_user_id')->nullable();
                $table->unsignedBigInteger('to_user_id')->nullable();
                $table->unsignedBigInteger('sale_id')->nullable();
                $table->string('reference_type', 40)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(
                    ['organization_id', 'unit_id', 'created_at'],
                    'serial_movements_unit_history_idx',
                );
                $table->index(
                    ['organization_id', 'movement_type', 'created_at'],
                    'serial_movements_type_date_idx',
                );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('serialized_inventory_movements');
        Schema::dropIfExists('serialized_inventory_identifiers');
        Schema::dropIfExists('serialized_inventory_units');

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'serial_unit_id')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('serial_unit_id');
                });
            }
        }

        if (Schema::hasTable('products') && Schema::hasColumn('products', 'track_imei')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('track_imei');
            });
        }
    }
};
