<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('spa_queue_entries') || Schema::hasColumn('spa_queue_entries', 'started_at')) {
            return;
        }

        Schema::table('spa_queue_entries', function (Blueprint $table) {
            $table->dateTime('started_at')->nullable()->after('arrived_at');
        });

        DB::table('spa_queue_entries')
            ->where('status', 'serving')
            ->whereNull('started_at')
            ->update(['started_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('spa_queue_entries') || ! Schema::hasColumn('spa_queue_entries', 'started_at')) {
            return;
        }

        Schema::table('spa_queue_entries', function (Blueprint $table) {
            $table->dropColumn('started_at');
        });
    }
};
