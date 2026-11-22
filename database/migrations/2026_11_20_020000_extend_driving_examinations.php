<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_exam_bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_exam_bookings', 'reference')) {
                $table->string('reference', 30)->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'licence_category')) {
                $table->string('licence_category', 10)->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'examiner')) {
                $table->string('examiner', 120)->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'instructor_id')) {
                $table->unsignedBigInteger('instructor_id')->nullable()->index();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'attempt_number')) {
                $table->unsignedSmallInteger('attempt_number')->default(1);
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'practical')) {
                $table->json('practical')->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'recommendations')) {
                $table->text('recommendations')->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'retake_recommended')) {
                $table->boolean('retake_recommended')->default(false);
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'eligibility')) {
                $table->json('eligibility')->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'override_reason')) {
                $table->string('override_reason', 500)->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'notified_at')) {
                $table->timestamp('notified_at')->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'started_at')) {
                $table->timestamp('started_at')->nullable();
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'completed_at')) {
                $table->timestamp('completed_at')->nullable();
            }
        });

        Schema::table('driving_question_bank', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_question_bank', 'tags')) {
                $table->json('tags')->nullable();
            }
            if (! Schema::hasColumn('driving_question_bank', 'licence_category')) {
                $table->string('licence_category', 10)->nullable();
            }
        });

        if (! Schema::hasTable('driving_exam_settings')) {
            Schema::create('driving_exam_settings', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id')->unique();
                $table->decimal('pass_mark', 5, 2)->default(70);
                $table->unsignedTinyInteger('attempt_limit')->default(1);
                $table->decimal('retake_fee', 10, 2)->default(0);
                $table->json('eligibility')->nullable();
                $table->json('notifications')->nullable();
                $table->json('practical_template')->nullable();
                $table->timestamps();
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('driving_exam_settings');

        Schema::table('driving_question_bank', function (Blueprint $table) {
            foreach (['tags', 'licence_category'] as $column) {
                if (Schema::hasColumn('driving_question_bank', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('driving_exam_bookings', function (Blueprint $table) {
            foreach ([
                'reference', 'licence_category', 'examiner', 'instructor_id', 'attempt_number', 'practical',
                'recommendations', 'retake_recommended', 'eligibility', 'override_reason',
                'notified_at', 'started_at', 'completed_at',
            ] as $column) {
                if (Schema::hasColumn('driving_exam_bookings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
