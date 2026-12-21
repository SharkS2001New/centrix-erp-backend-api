<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customers') || Schema::hasColumn('customers', 'address')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->text('address')->nullable()->after('town');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('customers') || ! Schema::hasColumn('customers', 'address')) {
            return;
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn('address');
        });
    }
};
