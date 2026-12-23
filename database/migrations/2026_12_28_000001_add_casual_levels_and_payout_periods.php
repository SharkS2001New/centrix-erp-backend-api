<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_laborer_levels')) {
            Schema::create('service_laborer_levels', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('organization_id');
                $table->string('name', 80);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['organization_id', 'name'], 'service_laborer_levels_org_name_unique');
                $table->index(['organization_id', 'is_active'], 'service_laborer_levels_org_active_idx');
            });
        }

        if (Schema::hasTable('service_laborers')) {
            Schema::table('service_laborers', function (Blueprint $table): void {
                if (! Schema::hasColumn('service_laborers', 'id_number')) {
                    $table->string('id_number', 50)->nullable()->after('phone');
                }
                if (! Schema::hasColumn('service_laborers', 'level_id')) {
                    $table->unsignedBigInteger('level_id')->nullable()->after('id_number');
                    $table->index(['organization_id', 'level_id'], 'service_laborers_org_level_idx');
                }
            });
        }

        if (! Schema::hasTable('product_service_casual_rates')) {
            Schema::create('product_service_casual_rates', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('organization_id');
                $table->string('product_code', 200);
                $table->unsignedBigInteger('level_id');
                $table->decimal('amount', 15, 2);
                $table->timestamps();
                $table->unique(
                    ['organization_id', 'product_code', 'level_id'],
                    'product_service_casual_rates_unique',
                );
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'service_casual_assignments')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->json('service_casual_assignments')->nullable();
                });
            }
        }

        if (Schema::hasTable('service_laborer_earnings')) {
            Schema::table('service_laborer_earnings', function (Blueprint $table): void {
                if (! Schema::hasColumn('service_laborer_earnings', 'sale_id')) {
                    $table->unsignedBigInteger('sale_id')->nullable()->after('recorded_by');
                    $table->index(['organization_id', 'sale_id'], 'service_laborer_earnings_sale_idx');
                }
                if (! Schema::hasColumn('service_laborer_earnings', 'sale_item_id')) {
                    $table->unsignedBigInteger('sale_item_id')->nullable()->after('sale_id');
                }
                if (! Schema::hasColumn('service_laborer_earnings', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable()->after('sale_item_id');
                }
            });
        }

        foreach (['service_laborer_payouts', 'service_laborer_weekly_payout_groups'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (! Schema::hasColumn($tableName, 'period_start')) {
                    $table->date('period_start')->nullable()->after('week_start');
                }
                if (! Schema::hasColumn($tableName, 'period_end')) {
                    $table->date('period_end')->nullable()->after('period_start');
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['service_laborer_payouts', 'service_laborer_weekly_payout_groups'] as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                if (Schema::hasColumn($tableName, 'period_end')) {
                    $table->dropColumn('period_end');
                }
                if (Schema::hasColumn($tableName, 'period_start')) {
                    $table->dropColumn('period_start');
                }
            });
        }

        if (Schema::hasTable('service_laborer_earnings')) {
            Schema::table('service_laborer_earnings', function (Blueprint $table): void {
                foreach (['reversed_at', 'sale_item_id', 'sale_id'] as $column) {
                    if (Schema::hasColumn('service_laborer_earnings', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        foreach (['cart_lines', 'sale_items'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'service_casual_assignments')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('service_casual_assignments');
                });
            }
        }

        Schema::dropIfExists('product_service_casual_rates');

        if (Schema::hasTable('service_laborers')) {
            Schema::table('service_laborers', function (Blueprint $table): void {
                if (Schema::hasColumn('service_laborers', 'level_id')) {
                    $table->dropIndex('service_laborers_org_level_idx');
                    $table->dropColumn('level_id');
                }
                if (Schema::hasColumn('service_laborers', 'id_number')) {
                    $table->dropColumn('id_number');
                }
            });
        }

        Schema::dropIfExists('service_laborer_levels');
    }
};
