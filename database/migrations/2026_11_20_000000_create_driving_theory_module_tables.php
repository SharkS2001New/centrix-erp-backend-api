<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_courses', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_courses', 'category')) {
                $table->string('category', 80)->nullable()->after('licence_category');
            }
            if (! Schema::hasColumn('driving_courses', 'subcategory')) {
                $table->string('subcategory', 80)->nullable()->after('category');
            }
            if (! Schema::hasColumn('driving_courses', 'image_url')) {
                $table->string('image_url', 500)->nullable()->after('description');
            }
            if (! Schema::hasColumn('driving_courses', 'currency')) {
                $table->char('currency', 3)->default('KES')->after('price');
            }
            if (! Schema::hasColumn('driving_courses', 'duration_weeks')) {
                $table->unsignedSmallInteger('duration_weeks')->nullable()->after('lesson_minutes');
            }
            if (! Schema::hasColumn('driving_courses', 'theory_hours')) {
                $table->decimal('theory_hours', 6, 1)->default(0)->after('theory_lessons');
            }
            if (! Schema::hasColumn('driving_courses', 'practical_hours')) {
                $table->decimal('practical_hours', 6, 1)->default(0)->after('practical_lessons');
            }
            if (! Schema::hasColumn('driving_courses', 'attendance_requirement_percent')) {
                $table->unsignedTinyInteger('attendance_requirement_percent')->default(0);
            }
            if (! Schema::hasColumn('driving_courses', 'assessment_requirements')) {
                $table->json('assessment_requirements')->nullable();
            }
            if (! Schema::hasColumn('driving_courses', 'prerequisites')) {
                $table->text('prerequisites')->nullable();
            }
            if (! Schema::hasColumn('driving_courses', 'certificate_enabled')) {
                $table->boolean('certificate_enabled')->default(false);
            }
            if (! Schema::hasColumn('driving_courses', 'certificate_title')) {
                $table->string('certificate_title', 160)->nullable();
            }
            if (! Schema::hasColumn('driving_courses', 'archived_at')) {
                $table->timestamp('archived_at')->nullable();
            }
            if (! Schema::hasIndex('driving_courses', ['organization_id', 'category'])) {
                $table->index(['organization_id', 'category']);
            }
        });

        if (! Schema::hasTable('driving_course_instructors')) {
            Schema::create('driving_course_instructors', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('course_id')->constrained('driving_courses')->cascadeOnDelete();
                $table->foreignId('instructor_id')->constrained('driving_instructors')->cascadeOnDelete();
                $table->timestamps();
                $table->unique(['course_id', 'instructor_id']);
                $table->index(['organization_id', 'instructor_id']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_curriculum_templates')) {
            Schema::create('driving_curriculum_templates', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('course_id')->constrained('driving_courses')->cascadeOnDelete();
                $table->string('name');
                $table->string('description', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index(['organization_id', 'course_id']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_curriculum_modules')) {
            Schema::create('driving_curriculum_modules', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('template_id')->constrained('driving_curriculum_templates')->cascadeOnDelete();
                $table->string('name');
                $table->text('description')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index(['template_id', 'sort_order']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_curriculum_units')) {
            Schema::create('driving_curriculum_units', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('module_id')->constrained('driving_curriculum_modules')->cascadeOnDelete();
                $table->string('name');
                $table->text('description')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index(['module_id', 'sort_order']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_curriculum_topics')) {
            Schema::create('driving_curriculum_topics', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('unit_id')->constrained('driving_curriculum_units')->cascadeOnDelete();
                $table->string('name');
                $table->text('description')->nullable();
                $table->text('objectives')->nullable();
                $table->unsignedSmallInteger('duration_minutes')->default(60);
                $table->unsignedSmallInteger('theory_minutes')->default(0);
                $table->unsignedSmallInteger('practical_minutes')->default(0);
                $table->string('training_method', 40)->nullable();
                $table->text('instructor_notes')->nullable();
                $table->string('assessment_requirement', 200)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index(['unit_id', 'sort_order']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_topic_progress')) {
            Schema::create('driving_topic_progress', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('enrolment_id')->constrained('driving_enrolments')->cascadeOnDelete();
                $table->foreignId('topic_id')->constrained('driving_curriculum_topics')->cascadeOnDelete();
                $table->string('status', 20)->default('not_started');
                $table->timestamp('completed_at')->nullable();
                $table->unsignedBigInteger('completed_by')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->unique(['enrolment_id', 'topic_id']);
                $table->index(['organization_id', 'status']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_theory_sessions')) {
            Schema::create('driving_theory_sessions', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->integer('branch_id')->nullable();
                $table->foreignId('course_id')->constrained('driving_courses')->cascadeOnDelete();
                $table->foreignId('module_id')->nullable()->constrained('driving_curriculum_modules')->nullOnDelete();
                $table->foreignId('unit_id')->nullable()->constrained('driving_curriculum_units')->nullOnDelete();
                $table->foreignId('topic_id')->nullable()->constrained('driving_curriculum_topics')->nullOnDelete();
                $table->foreignId('instructor_id')->nullable()->constrained('driving_instructors')->nullOnDelete();
                $table->string('classroom', 80)->nullable();
                $table->string('group_name', 80)->nullable();
                $table->dateTime('starts_at');
                $table->dateTime('ends_at');
                $table->unsignedSmallInteger('capacity')->nullable();
                $table->text('notes')->nullable();
                $table->string('status', 20)->default('scheduled');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
                $table->index(['organization_id', 'starts_at']);
                $table->index(['instructor_id', 'starts_at']);
                $table->index(['course_id', 'starts_at']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_theory_session_students')) {
            Schema::create('driving_theory_session_students', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('session_id')->constrained('driving_theory_sessions')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('driving_students')->cascadeOnDelete();
                $table->foreignId('enrolment_id')->nullable()->constrained('driving_enrolments')->nullOnDelete();
                $table->timestamps();
                $table->unique(['session_id', 'student_id']);
                $table->index(['organization_id', 'student_id']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_theory_attendance')) {
            Schema::create('driving_theory_attendance', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('session_id')->constrained('driving_theory_sessions')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('driving_students')->cascadeOnDelete();
                $table->string('status', 20)->default('present');
                $table->string('notes', 500)->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->dateTime('recorded_at');
                $table->timestamps();
                $table->unique(['session_id', 'student_id']);
                $table->index(['organization_id', 'student_id']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_question_bank')) {
            Schema::create('driving_question_bank', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('course_id')->nullable()->constrained('driving_courses')->cascadeOnDelete();
                $table->foreignId('module_id')->nullable()->constrained('driving_curriculum_modules')->nullOnDelete();
                $table->foreignId('topic_id')->nullable()->constrained('driving_curriculum_topics')->nullOnDelete();
                $table->text('question');
                $table->string('type', 30)->default('multiple_choice');
                $table->json('options')->nullable();
                $table->json('correct_answer')->nullable();
                $table->text('explanation')->nullable();
                $table->string('difficulty', 20)->default('medium');
                $table->decimal('marks', 6, 2)->default(1);
                $table->string('image_url', 500)->nullable();
                $table->string('category', 80)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index(['organization_id', 'course_id', 'topic_id'], 'dq_bank_org_course_topic_idx');
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_theory_assessments')) {
            Schema::create('driving_theory_assessments', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->integer('branch_id')->nullable();
                $table->foreignId('course_id')->constrained('driving_courses')->cascadeOnDelete();
                $table->string('name');
                $table->string('type', 30)->default('mock');
                $table->decimal('total_marks', 8, 2)->default(100);
                $table->decimal('pass_mark', 8, 2)->default(50);
                $table->unsignedSmallInteger('duration_minutes')->nullable();
                $table->unsignedSmallInteger('question_count')->nullable();
                $table->boolean('randomize_questions')->default(false);
                $table->boolean('shuffle_answers')->default(false);
                $table->unsignedTinyInteger('attempt_limit')->default(1);
                $table->boolean('auto_mark')->default(true);
                $table->string('retake_rules', 500)->nullable();
                $table->dateTime('available_from')->nullable();
                $table->dateTime('available_to')->nullable();
                $table->text('instructions')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->index(['organization_id', 'course_id']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_theory_assessment_questions')) {
            Schema::create('driving_theory_assessment_questions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('assessment_id')->constrained('driving_theory_assessments')->cascadeOnDelete();
                $table->foreignId('question_id')->constrained('driving_question_bank')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->decimal('marks', 6, 2)->nullable();
                $table->timestamps();
                $table->unique(['assessment_id', 'question_id'], 'dt_assessment_questions_unique');
            });
        }

        if (! Schema::hasTable('driving_theory_attempts')) {
            Schema::create('driving_theory_attempts', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('assessment_id')->constrained('driving_theory_assessments')->cascadeOnDelete();
                $table->foreignId('student_id')->constrained('driving_students')->cascadeOnDelete();
                $table->foreignId('enrolment_id')->nullable()->constrained('driving_enrolments')->nullOnDelete();
                $table->unsignedTinyInteger('attempt_number')->default(1);
                $table->dateTime('started_at');
                $table->dateTime('submitted_at')->nullable();
                $table->decimal('score', 8, 2)->default(0);
                $table->decimal('max_score', 8, 2)->default(0);
                $table->decimal('percentage', 5, 2)->default(0);
                $table->boolean('passed')->default(false);
                $table->unsignedInteger('duration_seconds')->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamps();
                $table->index(['organization_id', 'student_id', 'assessment_id'], 'dt_attempts_org_student_assess_idx');
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('driving_theory_attempt_answers')) {
            Schema::create('driving_theory_attempt_answers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('attempt_id')->constrained('driving_theory_attempts')->cascadeOnDelete();
                $table->foreignId('question_id')->constrained('driving_question_bank')->cascadeOnDelete();
                $table->json('answer')->nullable();
                $table->boolean('is_correct')->nullable();
                $table->decimal('marks_awarded', 6, 2)->default(0);
                $table->timestamps();
                $table->unique(['attempt_id', 'question_id'], 'dt_attempt_answers_unique');
            });
        }

        if (! Schema::hasTable('driving_completion_approvals')) {
            Schema::create('driving_completion_approvals', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->foreignId('enrolment_id')->constrained('driving_enrolments')->cascadeOnDelete();
                $table->string('status', 20)->default('pending');
                $table->json('checklist')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('approved_by')->nullable();
                $table->dateTime('approved_on')->nullable();
                $table->timestamps();
                $table->unique(['enrolment_id']);
                $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            });
        }

        Schema::table('driving_course_resources', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_course_resources', 'module_id')) {
                $table->foreignId('module_id')->nullable()->after('course_id')->constrained('driving_curriculum_modules')->nullOnDelete();
            }
            if (! Schema::hasColumn('driving_course_resources', 'unit_id')) {
                $table->foreignId('unit_id')->nullable()->after('module_id')->constrained('driving_curriculum_units')->nullOnDelete();
            }
            if (! Schema::hasColumn('driving_course_resources', 'topic_id')) {
                $table->foreignId('topic_id')->nullable()->after('unit_id')->constrained('driving_curriculum_topics')->nullOnDelete();
            }
            if (! Schema::hasColumn('driving_course_resources', 'file_path')) {
                $table->string('file_path', 500)->nullable()->after('url');
            }
            if (! Schema::hasColumn('driving_course_resources', 'mime_type')) {
                $table->string('mime_type', 100)->nullable()->after('file_path');
            }
            if (! Schema::hasColumn('driving_course_resources', 'file_size')) {
                $table->unsignedBigInteger('file_size')->nullable()->after('mime_type');
            }
        });
    }

    public function down(): void
    {
        Schema::table('driving_course_resources', function (Blueprint $table) {
            foreach (['module_id', 'unit_id', 'topic_id'] as $column) {
                if (Schema::hasColumn('driving_course_resources', $column)) {
                    $table->dropConstrainedForeignId($column);
                }
            }
            $columns = array_values(array_filter(
                ['file_path', 'mime_type', 'file_size'],
                fn (string $column) => Schema::hasColumn('driving_course_resources', $column),
            ));
            if ($columns) {
                $table->dropColumn($columns);
            }
        });

        foreach ([
            'driving_completion_approvals',
            'driving_theory_attempt_answers',
            'driving_theory_attempts',
            'driving_theory_assessment_questions',
            'driving_theory_assessments',
            'driving_question_bank',
            'driving_theory_attendance',
            'driving_theory_session_students',
            'driving_theory_sessions',
            'driving_topic_progress',
            'driving_curriculum_topics',
            'driving_curriculum_units',
            'driving_curriculum_modules',
            'driving_curriculum_templates',
            'driving_course_instructors',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('driving_courses', function (Blueprint $table) {
            $columns = array_values(array_filter([
                'category', 'subcategory', 'image_url', 'currency', 'duration_weeks',
                'theory_hours', 'practical_hours', 'attendance_requirement_percent',
                'assessment_requirements', 'prerequisites', 'certificate_enabled',
                'certificate_title', 'archived_at',
            ], fn (string $column) => Schema::hasColumn('driving_courses', $column)));
            if ($columns) {
                $table->dropColumn($columns);
            }
        });
    }
};
