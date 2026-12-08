<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Speed upgrade — composite index for the branch-scoped dated inventory aggregate.
 *
 * inventory_transactions (branch_id, created_at): the GET /sales inventory count
 * aggregate filters branch_id = N and a created_at date range. The existing
 * idx_branch_product(branch_id, product_code) only covers the branch prefix, so
 * the date range scans the whole branch (~80k of 160k rows). Equality on
 * branch_id then range on created_at lets the optimizer range-scan just the
 * matching window. Paired with the InventoryTransactionController rewrite that
 * makes the created_at predicate sargable (CAST(? AS DATE) half-open range).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_transactions')
            && ! $this->indexExists('inventory_transactions', 'idx_inv_txn_branch_created')
        ) {
            Schema::table('inventory_transactions', function (Blueprint $table) {
                $table->index(['branch_id', 'created_at'], 'idx_inv_txn_branch_created');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_transactions')
            && $this->indexExists('inventory_transactions', 'idx_inv_txn_branch_created')
        ) {
            Schema::table('inventory_transactions', function (Blueprint $table) {
                $table->dropIndex('idx_inv_txn_branch_created');
            });
        }
    }

    protected function indexExists(string $table, string $indexName): bool
    {
        $database = Schema::getConnection()->getDatabaseName();
        $rows = DB::select(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = ? AND table_name = ? AND index_name = ?
             LIMIT 1',
            [$database, $table, $indexName],
        );

        return $rows !== [];
    }
};
