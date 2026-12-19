<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            Schema::hasTable('customer_account_credit_transactions')
            && ! Schema::hasColumn('customer_account_credit_transactions', 'source_type')
        ) {
            Schema::table('customer_account_credit_transactions', function (Blueprint $table) {
                $table->string('source_type', 40)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (
            Schema::hasTable('customer_account_credit_transactions')
            && Schema::hasColumn('customer_account_credit_transactions', 'source_type')
        ) {
            Schema::table('customer_account_credit_transactions', function (Blueprint $table) {
                $table->dropColumn('source_type');
            });
        }
    }
};
