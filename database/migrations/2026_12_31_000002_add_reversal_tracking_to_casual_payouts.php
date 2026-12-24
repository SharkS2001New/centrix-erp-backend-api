<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('service_laborer_payouts')) {
            Schema::table('service_laborer_payouts', function (Blueprint $table): void {
                if (! Schema::hasColumn('service_laborer_payouts', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable();
                }
                if (! Schema::hasColumn('service_laborer_payouts', 'reversed_by')) {
                    $table->unsignedInteger('reversed_by')->nullable();
                }
                $table->index(
                    ['organization_id', 'branch_id', 'status', 'created_at'],
                    'service_laborer_payout_undo_idx',
                );
            });
        }

        if (Schema::hasTable('service_laborer_weekly_payout_groups')) {
            Schema::table('service_laborer_weekly_payout_groups', function (Blueprint $table): void {
                if (! Schema::hasColumn('service_laborer_weekly_payout_groups', 'reversed_at')) {
                    $table->timestamp('reversed_at')->nullable();
                }
                if (! Schema::hasColumn('service_laborer_weekly_payout_groups', 'reversed_by')) {
                    $table->unsignedInteger('reversed_by')->nullable();
                }
                $table->index(
                    ['organization_id', 'branch_id', 'status', 'created_at'],
                    'service_laborer_weekly_undo_idx',
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('service_laborer_weekly_payout_groups')) {
            Schema::table('service_laborer_weekly_payout_groups', function (Blueprint $table): void {
                $table->dropIndex('service_laborer_weekly_undo_idx');
                $table->dropColumn(['reversed_at', 'reversed_by']);
            });
        }

        if (Schema::hasTable('service_laborer_payouts')) {
            Schema::table('service_laborer_payouts', function (Blueprint $table): void {
                $table->dropIndex('service_laborer_payout_undo_idx');
                $table->dropColumn(['reversed_at', 'reversed_by']);
            });
        }
    }
};
