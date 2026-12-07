<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('attendance_mobile_devices')) {
            return;
        }

        Schema::table('attendance_mobile_devices', function (Blueprint $table) {
            if (! Schema::hasColumn('attendance_mobile_devices', 'device_secret_hash')) {
                $table->string('device_secret_hash', 64)->nullable()->after('is_active');
            }
            if (! Schema::hasColumn('attendance_mobile_devices', 'device_secret_previous_hash')) {
                $table->string('device_secret_previous_hash', 64)->nullable()->after('device_secret_hash');
            }
            if (! Schema::hasColumn('attendance_mobile_devices', 'device_secret_rotated_at')) {
                $table->timestamp('device_secret_rotated_at')->nullable()->after('device_secret_previous_hash');
            }
            if (! Schema::hasColumn('attendance_mobile_devices', 'pairing_code_hash')) {
                $table->string('pairing_code_hash', 255)->nullable()->after('device_secret_rotated_at');
            }
            if (! Schema::hasColumn('attendance_mobile_devices', 'pairing_code_expires_at')) {
                $table->timestamp('pairing_code_expires_at')->nullable()->after('pairing_code_hash');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('attendance_mobile_devices')) {
            return;
        }

        Schema::table('attendance_mobile_devices', function (Blueprint $table) {
            foreach ([
                'device_secret_hash',
                'device_secret_previous_hash',
                'device_secret_rotated_at',
                'pairing_code_hash',
                'pairing_code_expires_at',
            ] as $column) {
                if (Schema::hasColumn('attendance_mobile_devices', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
