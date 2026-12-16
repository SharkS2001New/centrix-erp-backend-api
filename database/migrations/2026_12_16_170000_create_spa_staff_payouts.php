<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('spa_staff_payouts')) {
            return;
        }

        Schema::create('spa_staff_payouts', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->integer('staff_id');
            $table->char('period', 7);
            $table->string('kind', 20);
            $table->decimal('amount', 14, 2);
            $table->string('note', 255)->nullable();
            $table->integer('paid_by')->nullable();
            $table->timestamp('paid_at');
            $table->index(['organization_id', 'period', 'staff_id'], 'spa_payout_org_period_staff');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spa_staff_payouts');
    }
};
