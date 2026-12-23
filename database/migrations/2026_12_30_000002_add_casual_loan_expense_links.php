<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_laborer_loans')) {
            return;
        }

        Schema::table('service_laborer_loans', function (Blueprint $table): void {
            if (! Schema::hasColumn('service_laborer_loans', 'expense_id')) {
                $table->unsignedInteger('expense_id')->nullable()->after('recorded_by');
            }
            if (! Schema::hasColumn('service_laborer_loans', 'action_request_id')) {
                $table->unsignedBigInteger('action_request_id')->nullable()->after('expense_id');
                $table->index('action_request_id', 'service_laborer_loans_action_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('service_laborer_loans')) {
            return;
        }

        Schema::table('service_laborer_loans', function (Blueprint $table): void {
            if (Schema::hasColumn('service_laborer_loans', 'action_request_id')) {
                $table->dropIndex('service_laborer_loans_action_idx');
                $table->dropColumn('action_request_id');
            }
            if (Schema::hasColumn('service_laborer_loans', 'expense_id')) {
                $table->dropColumn('expense_id');
            }
        });
    }
};
