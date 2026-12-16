<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('spa_services') && ! Schema::hasColumn('spa_services', 'processing_minutes')) {
            Schema::table('spa_services', function (Blueprint $table) {
                $table->unsignedSmallInteger('processing_minutes')->default(0)->after('duration_minutes');
            });
        }

        if (! Schema::hasTable('spa_client_profiles')) {
            Schema::create('spa_client_profiles', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('customer_num');
                $table->text('formula')->nullable();
                $table->text('allergies')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('patch_tested_at')->nullable();
                $table->timestamps();
                $table->unique(['organization_id', 'customer_num'], 'spa_client_profile_org_customer');
            });
        }

        if (! Schema::hasTable('spa_packages')) {
            Schema::create('spa_packages', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->unsignedBigInteger('customer_num');
                $table->string('name');
                $table->unsignedSmallInteger('total_sessions');
                $table->unsignedSmallInteger('remaining_sessions');
                $table->decimal('price', 14, 2)->default(0);
                $table->timestamps();
                $table->index(['organization_id', 'customer_num'], 'spa_packages_org_customer');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('spa_packages');
        Schema::dropIfExists('spa_client_profiles');
        if (Schema::hasColumn('spa_services', 'processing_minutes')) {
            Schema::table('spa_services', function (Blueprint $table) {
                $table->dropColumn('processing_minutes');
            });
        }
    }
};
