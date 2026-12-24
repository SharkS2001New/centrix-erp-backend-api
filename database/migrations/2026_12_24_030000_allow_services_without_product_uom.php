<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BACKUP_TABLE = 'product_service_uom_migration_backup';

    public function up(): void
    {
        if (! Schema::hasTable('products')
            || ! Schema::hasColumn('products', 'unit_id')
            || ! Schema::hasColumn('products', 'is_service')) {
            return;
        }

        if (! Schema::hasTable(self::BACKUP_TABLE)) {
            Schema::create(self::BACKUP_TABLE, function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->string('product_code', 200);
                $table->unsignedInteger('organization_id');
                $table->integer('unit_id');
                $table->unique(
                    ['organization_id', 'product_code'],
                    'product_service_uom_backup_product_unique',
                );
            });
        }

        DB::table('products')
            ->where('is_service', true)
            ->whereNotNull('unit_id')
            ->select(['product_code', 'organization_id', 'unit_id'])
            ->orderBy('id')
            ->chunk(500, function ($products): void {
                $backupRows = $products->map(static fn ($product): array => [
                    'product_code' => $product->product_code,
                    'organization_id' => $product->organization_id,
                    'unit_id' => $product->unit_id,
                ])->all();

                DB::table(self::BACKUP_TABLE)->insertOrIgnore($backupRows);
            });

        Schema::table('products', function (Blueprint $table): void {
            $table->integer('unit_id')->nullable()->change();
        });

        DB::table('products')
            ->where('is_service', true)
            ->update(['unit_id' => null]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'unit_id')) {
            return;
        }

        if (Schema::hasTable(self::BACKUP_TABLE)) {
            DB::table(self::BACKUP_TABLE)
                ->orderBy('id')
                ->chunkById(500, function ($rows): void {
                    foreach ($rows as $row) {
                        DB::table('products')
                            ->where('organization_id', $row->organization_id)
                            ->where('product_code', $row->product_code)
                            ->where('is_service', true)
                            ->update(['unit_id' => $row->unit_id]);
                    }
                });
        }

        if (Schema::hasColumn('products', 'is_service')) {
            DB::table('products')
                ->where('is_service', true)
                ->whereNull('unit_id')
                ->orderBy('id')
                ->chunkById(500, function ($products): void {
                    foreach ($products as $product) {
                        DB::table('products')
                            ->where('id', $product->id)
                            ->update([
                                'unit_id' => $this->fallbackUnitId((int) $product->organization_id),
                            ]);
                    }
                });
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->integer('unit_id')->nullable(false)->change();
        });

        if (Schema::hasTable(self::BACKUP_TABLE)) {
            Schema::drop(self::BACKUP_TABLE);
        }
    }

    private function fallbackUnitId(int $organizationId): int
    {
        if (! Schema::hasTable('uoms')) {
            throw new RuntimeException('Cannot restore service UOMs because the uoms table is missing.');
        }

        $organizationScoped = Schema::hasColumn('uoms', 'organization_id');
        $query = DB::table('uoms');
        if ($organizationScoped) {
            $query->where('organization_id', $organizationId);
        }

        $unitId = $query->orderBy('id')->value('id');
        if ($unitId !== null) {
            return (int) $unitId;
        }

        $values = [
            'conversion_factor' => 1,
            'full_name' => 'Each',
            'measure_name' => 'each',
            'small_packaging_label' => 'each',
            'uom_type' => 'piece',
            'is_base_unit' => true,
            'is_active' => true,
        ];
        if ($organizationScoped) {
            $values['organization_id'] = $organizationId;
        }
        if (Schema::hasColumn('uoms', 'uses_small_packaging')) {
            $values['uses_small_packaging'] = true;
        }
        if (Schema::hasColumn('uoms', 'created_at')) {
            $values['created_at'] = now();
        }

        return (int) DB::table('uoms')->insertGetId(
            array_intersect_key($values, array_flip(Schema::getColumnListing('uoms'))),
        );
    }
};
