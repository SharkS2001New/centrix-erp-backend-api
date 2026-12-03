<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations') || Schema::hasColumn('organizations', 'billing_cycle_preference')) {
            return;
        }

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('billing_cycle_preference', 16)->default('both');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('organizations') || ! Schema::hasColumn('organizations', 'billing_cycle_preference')) {
            return;
        }

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('billing_cycle_preference');
        });
    }
};
