<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_plans')) {
            return;
        }

        Schema::table('platform_plans', function (Blueprint $table) {
            if (! Schema::hasColumn('platform_plans', 'installment_interval_months')) {
                $table->unsignedTinyInteger('installment_interval_months')->nullable();
            }
            if (! Schema::hasColumn('platform_plans', 'installment_amount')) {
                $table->decimal('installment_amount', 14, 2)->nullable();
            }
            if (! Schema::hasColumn('platform_plans', 'renewal_enabled')) {
                $table->boolean('renewal_enabled')->default(true);
            }
            if (! Schema::hasColumn('platform_plans', 'minimum_seat_count')) {
                $table->unsignedInteger('minimum_seat_count')->default(1);
            }
        });

        if (! Schema::hasColumn('platform_plans', 'name')
            || ! Schema::hasColumn('platform_plans', 'seat_limit')
            || ! Schema::hasTable('platform_subscriptions')
        ) {
            return;
        }

        $starterIds = DB::table('platform_plans')
            ->whereRaw('LOWER(TRIM(name)) = ?', ['shop starter'])
            ->pluck('id');

        foreach ($starterIds as $planId) {
            $plan = DB::table('platform_plans')->where('id', $planId)->first(['seat_limit']);
            DB::table('platform_plans')->where('id', $planId)->update([
                'seat_limit' => max(10, (int) ($plan?->seat_limit ?? 1)),
                'minimum_seat_count' => 10,
            ]);
        }

        if ($starterIds->isNotEmpty() && Schema::hasColumn('platform_subscriptions', 'seat_count')) {
            DB::table('platform_subscriptions')
                ->whereIn('plan_id', $starterIds)
                ->where('seat_count', '<', 10)
                ->update(['seat_count' => 10]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('platform_plans')) {
            return;
        }

        $columns = array_values(array_filter([
            'installment_interval_months',
            'installment_amount',
            'renewal_enabled',
            'minimum_seat_count',
        ], fn (string $column) => Schema::hasColumn('platform_plans', $column)));

        if ($columns !== []) {
            Schema::table('platform_plans', fn (Blueprint $table) => $table->dropColumn($columns));
        }
    }
};
