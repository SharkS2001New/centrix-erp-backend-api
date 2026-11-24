<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_notifications', function (Blueprint $table) {
            $table->string('subject_type', 40)->nullable()->after('student_id');
            $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');
            $table->timestamp('sent_at')->nullable()->after('status');
            $table->index(['organization_id', 'template', 'subject_type', 'subject_id'], 'driving_notifications_dedupe_idx');
        });
    }

    public function down(): void
    {
        Schema::table('driving_notifications', function (Blueprint $table) {
            $table->dropIndex('driving_notifications_dedupe_idx');
            $table->dropColumn(['subject_type', 'subject_id', 'sent_at']);
        });
    }
};
