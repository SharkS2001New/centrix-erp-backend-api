<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('branch_stock_transfers')) {
            return;
        }

        Schema::table('branch_stock_transfers', function (Blueprint $table) {
            if (! Schema::hasColumn('branch_stock_transfers', 'status')) {
                $table->string('status', 20)->default('completed')->after('notes');
                $table->index(
                    ['organization_id', 'to_branch_id', 'status'],
                    'branch_stock_transfer_acceptance_lookup',
                );
            }
            if (! Schema::hasColumn('branch_stock_transfers', 'accepted_by')) {
                $table->integer('accepted_by')->nullable()->after('created_by');
            }
            if (! Schema::hasColumn('branch_stock_transfers', 'accepted_at')) {
                $table->timestamp('accepted_at')->nullable()->after('accepted_by');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('branch_stock_transfers')) {
            return;
        }

        Schema::table('branch_stock_transfers', function (Blueprint $table) {
            if (Schema::hasColumn('branch_stock_transfers', 'status')) {
                $table->dropIndex('branch_stock_transfer_acceptance_lookup');
                $table->dropColumn('status');
            }
            foreach (['accepted_by', 'accepted_at'] as $column) {
                if (Schema::hasColumn('branch_stock_transfers', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
