<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_licence_payments')) {
            return;
        }

        Schema::table('platform_licence_payments', function (Blueprint $table) {
            if (! Schema::hasColumn('platform_licence_payments', 'coverage_period_start')) {
                $table->date('coverage_period_start')->nullable();
            }
            if (! Schema::hasColumn('platform_licence_payments', 'coverage_period_end')) {
                $table->date('coverage_period_end')->nullable();
            }
            if (! Schema::hasColumn('platform_licence_payments', 'manual_reference')) {
                $table->string('manual_reference', 120)->nullable();
            }
            if (! Schema::hasColumn('platform_licence_payments', 'manual_note')) {
                $table->text('manual_note')->nullable();
            }
            if (! Schema::hasColumn('platform_licence_payments', 'recorded_by')) {
                $table->unsignedBigInteger('recorded_by')->nullable();
            }
        });

        Schema::table('platform_licence_payments', function (Blueprint $table) {
            $table->unique(['organization_id', 'manual_reference'], 'platform_licence_payment_manual_ref_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('platform_licence_payments')) {
            return;
        }

        Schema::table('platform_licence_payments', function (Blueprint $table) {
            $table->dropUnique('platform_licence_payment_manual_ref_unique');
            foreach ([
                'coverage_period_start',
                'coverage_period_end',
                'manual_reference',
                'manual_note',
                'recorded_by',
            ] as $column) {
                if (Schema::hasColumn('platform_licence_payments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
