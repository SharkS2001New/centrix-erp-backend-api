<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driving_exam_bookings', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->foreignId('student_id')->constrained('driving_students')->cascadeOnDelete();
            $table->foreignId('enrolment_id')->nullable()->constrained('driving_enrolments')->nullOnDelete();
            $table->string('kind', 20)->default('practical');
            $table->date('scheduled_on');
            $table->string('scheduled_time', 10)->nullable();
            $table->string('location', 160)->nullable();
            $table->string('status', 20)->default('booked');
            $table->decimal('score', 6, 2)->nullable();
            $table->string('notes', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'scheduled_on'], 'drv_exam_date_idx');
            $table->index(['organization_id', 'student_id'], 'drv_exam_student_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driving_exam_bookings');
    }
};
