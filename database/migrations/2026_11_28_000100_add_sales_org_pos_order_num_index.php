<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sales')) {
            return;
        }

        Schema::table('sales', function (Blueprint $table) {
            if (! $this->indexExists('sales', 'idx_sales_org_pos_order_num')) {
                // Exact POS ticket search filters organization_id = ? AND (order_num = ?
                // OR pos_order_num = ?). order_num already resolves via uq_org_order_num,
                // but pos_order_num had no org-leading index, so the OR branch forced a
                // full table scan. This gives the POS side of the OR a selective path so
                // the optimizer can index-merge the two branches instead of scanning.
                $table->index(['organization_id', 'pos_order_num'], 'idx_sales_org_pos_order_num');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('sales')) {
            return;
        }

        Schema::table('sales', function (Blueprint $table) {
            if ($this->indexExists('sales', 'idx_sales_org_pos_order_num')) {
                $table->dropIndex('idx_sales_org_pos_order_num');
            }
        });
    }

    protected function indexExists(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $meta) {
            if (($meta['name'] ?? '') === $index) {
                return true;
            }
        }

        return false;
    }
};
