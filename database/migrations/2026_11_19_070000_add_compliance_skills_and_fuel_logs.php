<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_students', function (Blueprint $table) {
            $table->string('learner_permit_number', 60)->nullable()->after('id_document_number');
            $table->date('learner_permit_expires_on')->nullable()->after('learner_permit_number');
        });

        Schema::table('driving_instructors', function (Blueprint $table) {
            $table->date('licence_expires_on')->nullable()->after('licence_info');
        });

        Schema::table('driving_lessons', function (Blueprint $table) {
            $table->unsignedInteger('start_odometer')->nullable()->after('feedback');
            $table->unsignedInteger('end_odometer')->nullable()->after('start_odometer');
        });

        Schema::create('driving_skill_ratings', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->foreignId('lesson_id')->unique()->constrained('driving_lessons')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('driving_students')->cascadeOnDelete();
            $table->foreignId('instructor_id')->nullable()->constrained('driving_instructors')->nullOnDelete();
            $table->date('rated_on');
            $table->unsignedTinyInteger('vehicle_control')->default(0);
            $table->unsignedTinyInteger('observation')->default(0);
            $table->unsignedTinyInteger('manoeuvres')->default(0);
            $table->unsignedTinyInteger('road_craft')->default(0);
            $table->unsignedTinyInteger('confidence')->default(0);
            $table->unsignedTinyInteger('overall')->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'student_id', 'rated_on'], 'drv_skill_student_idx');
            $table->index(['organization_id', 'instructor_id'], 'drv_skill_instructor_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });

        Schema::create('driving_fuel_logs', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->foreignId('vehicle_id')->constrained('driving_vehicles')->cascadeOnDelete();
            $table->date('filled_on');
            $table->decimal('litres', 10, 2);
            $table->decimal('cost', 12, 2);
            $table->unsignedInteger('odometer')->nullable();
            $table->string('station', 120)->nullable();
            $table->string('notes', 255)->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'vehicle_id', 'filled_on'], 'drv_fuel_vehicle_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driving_fuel_logs');
        Schema::dropIfExists('driving_skill_ratings');

        Schema::table('driving_lessons', function (Blueprint $table) {
            $table->dropColumn(['start_odometer', 'end_odometer']);
        });

        Schema::table('driving_instructors', function (Blueprint $table) {
            $table->dropColumn('licence_expires_on');
        });

        Schema::table('driving_students', function (Blueprint $table) {
            $table->dropColumn(['learner_permit_number', 'learner_permit_expires_on']);
        });
    }
};
