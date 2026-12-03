<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BRANCH_INDEX = 'price_history_org_branch_changed_idx';

    public function up(): void
    {
        if (! Schema::hasColumn('price_history', 'branch_id')) {
            Schema::table('price_history', function (Blueprint $table): void {
                $table->integer('branch_id')->nullable()->after('organization_id');
            });
        }

        $hasBranchIndex = collect(Schema::getIndexes('price_history'))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === self::BRANCH_INDEX);
        if (! $hasBranchIndex) {
            Schema::table('price_history', function (Blueprint $table): void {
                $table->index(
                    ['organization_id', 'branch_id', 'changed_at'],
                    self::BRANCH_INDEX,
                );
            });
        }

        DB::table('price_history')
            ->join('products', function ($join): void {
                $join->on('price_history.product_code', '=', 'products.product_code')
                    ->on('price_history.organization_id', '=', 'products.organization_id');
            })
            ->whereNull('price_history.branch_id')
            ->update(['price_history.branch_id' => DB::raw('products.branch_id')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('price_history', 'branch_id')) {
            $hasBranchIndex = collect(Schema::getIndexes('price_history'))
                ->contains(fn (array $index): bool => ($index['name'] ?? null) === self::BRANCH_INDEX);
            Schema::table('price_history', function (Blueprint $table) use ($hasBranchIndex): void {
                if ($hasBranchIndex) {
                    $table->dropIndex(self::BRANCH_INDEX);
                }
                $table->dropColumn('branch_id');
            });
        }
    }
};
