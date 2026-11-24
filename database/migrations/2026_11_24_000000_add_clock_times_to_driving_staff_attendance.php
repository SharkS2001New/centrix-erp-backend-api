<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_staff_attendance', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_staff_attendance', 'check_in')) {
                $table->time('check_in')->nullable()->after('status');
            }
            if (! Schema::hasColumn('driving_staff_attendance', 'check_out')) {
                $table->time('check_out')->nullable()->after('check_in');
            }
            if (! Schema::hasColumn('driving_staff_attendance', 'source')) {
                $table->string('source', 20)->default('manual')->after('notes');
            }
            if (! Schema::hasColumn('driving_staff_attendance', 'device_identifier')) {
                $table->string('device_identifier', 100)->nullable()->after('source');
            }
        });
    }

    public function down(): void
    {
        Schema::table('driving_staff_attendance', function (Blueprint $table) {
            foreach (['device_identifier', 'source', 'check_out', 'check_in'] as $column) {
                if (Schema::hasColumn('driving_staff_attendance', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
