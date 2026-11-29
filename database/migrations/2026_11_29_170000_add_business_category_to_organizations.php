<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations') || Schema::hasColumn('organizations', 'business_category')) {
            return;
        }

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('business_category', 20)->default('other')->after('business_type');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('organizations') && Schema::hasColumn('organizations', 'business_category')) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->dropColumn('business_category');
            });
        }
    }
};
