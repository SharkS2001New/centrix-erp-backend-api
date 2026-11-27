<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations') || Schema::hasColumn('organizations', 'additional_info')) {
            return;
        }

        Schema::table('organizations', function (Blueprint $table) {
            $table->text('additional_info')->nullable()->after('vat_regno');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('organizations') && Schema::hasColumn('organizations', 'additional_info')) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->dropColumn('additional_info');
            });
        }
    }
};
