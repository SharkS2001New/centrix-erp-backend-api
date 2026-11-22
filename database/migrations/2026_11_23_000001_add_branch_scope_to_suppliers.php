<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('suppliers', 'branch_id')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->integer('branch_id')->nullable()->after('organization_id');
            });
        }

        if (! $this->foreignKeyExists()) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            });
        }

        if (! $this->indexExists('suppliers_org_branch_idx')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->index(['organization_id', 'branch_id'], 'suppliers_org_branch_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            if ($this->foreignKeyExists()) {
                $table->dropForeign(['branch_id']);
            }
            if ($this->indexExists('suppliers_org_branch_idx')) {
                $table->dropIndex('suppliers_org_branch_idx');
            }
            if (Schema::hasColumn('suppliers', 'branch_id')) {
                $table->dropColumn('branch_id');
            }
        });
    }

    protected function foreignKeyExists(): bool
    {
        $database = Schema::getConnection()->getDatabaseName();

        return (bool) Schema::getConnection()->selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?
               AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?
             LIMIT 1',
            [$database, 'suppliers', 'branch_id', 'branches', 'id'],
        );
    }

    protected function indexExists(string $name): bool
    {
        $database = Schema::getConnection()->getDatabaseName();

        return (bool) Schema::getConnection()->selectOne(
            'SELECT INDEX_NAME FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?
             LIMIT 1',
            [$database, 'suppliers', $name],
        );
    }
};
