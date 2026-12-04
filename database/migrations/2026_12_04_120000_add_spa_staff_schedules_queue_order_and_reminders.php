<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spa_staff_schedules', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id');
            $table->integer('staff_id');
            $table->unsignedTinyInteger('day_of_week');
            $table->boolean('is_working')->default(false);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->time('break_start')->nullable();
            $table->time('break_end')->nullable();
            $table->timestamps();
            $table->unique(
                ['organization_id', 'branch_id', 'staff_id', 'day_of_week'],
                'spa_staff_schedule_day_unique',
            );
            $table->index(
                ['organization_id', 'branch_id', 'staff_id'],
                'spa_staff_schedule_staff_index',
            );
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('staff_id')->references('id')->on('employees')->cascadeOnDelete();
        });

        Schema::table('spa_queue_entries', function (Blueprint $table) {
            $table->unsignedInteger('queue_position')->default(0);
            $table->index(
                ['organization_id', 'branch_id', 'status', 'queue_position'],
                'spa_queue_order_index',
            );
        });

        Schema::table('spa_appointments', function (Blueprint $table) {
            $table->timestamp('reminder_sent_at')->nullable();
            $table->index(
                ['status', 'starts_at', 'reminder_sent_at'],
                'spa_appointment_reminder_index',
            );
        });
    }

    public function down(): void
    {
        Schema::table('spa_appointments', function (Blueprint $table) {
            $table->dropIndex('spa_appointment_reminder_index');
            $table->dropColumn('reminder_sent_at');
        });

        Schema::table('spa_queue_entries', function (Blueprint $table) {
            $table->dropIndex('spa_queue_order_index');
            $table->dropColumn('queue_position');
        });

        Schema::dropIfExists('spa_staff_schedules');
    }
};
