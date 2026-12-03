<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('retail_package_settings')) {
            return;
        }

        Schema::table('retail_package_settings', function (Blueprint $table): void {
            if (! Schema::hasColumn('retail_package_settings', 'organization_id')) {
                $table->integer('organization_id')->nullable()->after('product_code');
            }
            if (! Schema::hasColumn('retail_package_settings', 'product_id')) {
                $table->integer('product_id')->nullable()->after('organization_id');
            }
            if (! Schema::hasColumn('retail_package_settings', 'backfill_source_id')) {
                $table->integer('backfill_source_id')->nullable()->after('product_id');
            }
        });

        if (! $this->indexExists('rps_org_product_idx')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->index(['organization_id', 'product_code'], 'rps_org_product_idx');
            });
        }
        if (! $this->indexExists('rps_product_id_idx')) {
            Schema::table('retail_package_settings', function (Blueprint $table): void {
                $table->index('product_id', 'rps_product_id_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('retail_package_settings')) {
            return;
        }
        if ($this->indexExists('uq_rps_org_product_code')) {
            return;
        }
        if (
            Schema::hasColumn('retail_package_settings', 'organization_id')
            && DB::table('retail_package_settings')->whereNotNull('organization_id')->exists()
        ) {
            throw new RuntimeException(
                'Retail package tenant columns contain migrated data and cannot be removed safely.',
            );
        }

        foreach (['rps_org_product_idx', 'rps_product_id_idx'] as $index) {
            if ($this->indexExists($index)) {
                Schema::table('retail_package_settings', function (Blueprint $table) use ($index): void {
                    $table->dropIndex($index);
                });
            }
        }

        $columns = array_values(array_filter(
            ['backfill_source_id', 'product_id', 'organization_id'],
            fn (string $column): bool => Schema::hasColumn('retail_package_settings', $column),
        ));
        if ($columns !== []) {
            Schema::table('retail_package_settings', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }

    protected function indexExists(string $index): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'retail_package_settings')
            ->where('index_name', $index)
            ->exists();
    }
};
