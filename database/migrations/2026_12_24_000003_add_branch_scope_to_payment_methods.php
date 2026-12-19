<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_methods') || Schema::hasColumn('payment_methods', 'branch_id')) {
            return;
        }

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->integer('branch_id')->nullable()->after('is_active');
            $table->index('branch_id', 'idx_payment_methods_branch_id');
            $table->foreign('branch_id')
                ->references('id')
                ->on('branches');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payment_methods') || ! Schema::hasColumn('payment_methods', 'branch_id')) {
            return;
        }

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->dropForeign(['branch_id']);
            $table->dropIndex('idx_payment_methods_branch_id');
            $table->dropColumn('branch_id');
        });
    }
};
