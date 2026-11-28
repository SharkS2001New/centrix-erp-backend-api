<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('expense_groups')
            && ! Schema::hasColumn('expense_groups', 'deleted_at')
        ) {
            Schema::table('expense_groups', function (Blueprint $table) {
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('expense_groups')
            && Schema::hasColumn('expense_groups', 'deleted_at')
        ) {
            Schema::table('expense_groups', function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }
};
