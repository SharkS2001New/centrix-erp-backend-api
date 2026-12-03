<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BRANCH_INDEX = 'hosp_recipe_org_branch_idx';

    public function up(): void
    {
        DB::statement(
            'ALTER TABLE hospitality_recipes MODIFY menu_product_code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL',
        );
        DB::statement(
            'ALTER TABLE hospitality_recipe_ingredients MODIFY ingredient_product_code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NOT NULL',
        );

        if (! Schema::hasColumn('hospitality_recipes', 'branch_id')) {
            Schema::table('hospitality_recipes', function (Blueprint $table): void {
                $table->integer('branch_id')->nullable()->after('organization_id');
            });
        }

        $hasBranchIndex = collect(Schema::getIndexes('hospitality_recipes'))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === self::BRANCH_INDEX);
        if (! $hasBranchIndex) {
            Schema::table('hospitality_recipes', function (Blueprint $table): void {
                $table->index(['organization_id', 'branch_id'], self::BRANCH_INDEX);
            });
        }

        DB::table('hospitality_recipes')
            ->join('products', function ($join): void {
                $join->on('hospitality_recipes.organization_id', '=', 'products.organization_id')
                    ->whereRaw('hospitality_recipes.menu_product_code = products.product_code');
            })
            ->whereNull('hospitality_recipes.branch_id')
            ->update(['hospitality_recipes.branch_id' => DB::raw('products.branch_id')]);
    }

    public function down(): void
    {
        DB::statement(
            'ALTER TABLE hospitality_recipes MODIFY menu_product_code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL',
        );
        DB::statement(
            'ALTER TABLE hospitality_recipe_ingredients MODIFY ingredient_product_code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL',
        );

        if (Schema::hasColumn('hospitality_recipes', 'branch_id')) {
            $hasBranchIndex = collect(Schema::getIndexes('hospitality_recipes'))
                ->contains(fn (array $index): bool => ($index['name'] ?? null) === self::BRANCH_INDEX);
            Schema::table('hospitality_recipes', function (Blueprint $table) use ($hasBranchIndex): void {
                if ($hasBranchIndex) {
                    $table->dropIndex(self::BRANCH_INDEX);
                }
                $table->dropColumn('branch_id');
            });
        }
    }
};
