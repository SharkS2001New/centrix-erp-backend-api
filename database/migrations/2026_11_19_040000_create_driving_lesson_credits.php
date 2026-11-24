<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driving_lesson_credits', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id')->nullable();
            $table->foreignId('student_id')->constrained('driving_students')->cascadeOnDelete();
            $table->foreignId('enrolment_id')->nullable()->constrained('driving_enrolments')->nullOnDelete();
            $table->foreignId('lesson_id')->nullable()->constrained('driving_lessons')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('driving_invoices')->nullOnDelete();
            $table->string('kind', 20);
            $table->string('lesson_type', 20);
            $table->smallInteger('quantity');
            $table->decimal('unit_price', 14, 2)->default(0);
            $table->decimal('amount', 14, 2)->default(0);
            $table->date('occurred_on');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique('lesson_id');
            $table->index(['organization_id', 'student_id', 'lesson_type'], 'drv_credits_student_idx');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driving_lesson_credits');
    }
};
