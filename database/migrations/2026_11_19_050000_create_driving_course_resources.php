<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('driving_course_resources', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->foreignId('course_id')->constrained('driving_courses')->cascadeOnDelete();
            $table->string('kind', 20)->default('material');
            $table->string('title');
            $table->string('summary', 500)->nullable();
            $table->text('body')->nullable();
            $table->string('url', 500)->nullable();
            $table->unsignedSmallInteger('duration_minutes')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['organization_id', 'course_id', 'kind']);
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('driving_course_resources');
    }
};
