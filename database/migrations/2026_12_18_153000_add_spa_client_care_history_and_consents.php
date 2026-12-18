<?php

use App\Services\Erp\PermissionMatrixService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('spa_client_care_history')) {
            Schema::create('spa_client_care_history', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('customer_num');
                $table->text('formula')->nullable();
                $table->text('allergies')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('patch_tested_at')->nullable();
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamp('recorded_at');
                $table->foreign('organization_id')
                    ->references('id')
                    ->on('organizations')
                    ->cascadeOnDelete();
                $table->foreign('recorded_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->index(
                    ['organization_id', 'customer_num', 'recorded_at'],
                    'spa_care_history_org_client_time',
                );
            });
        }

        if (! Schema::hasTable('spa_client_consents')) {
            Schema::create('spa_client_consents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id');
                $table->unsignedBigInteger('customer_num');
                $table->string('consent_type', 40);
                $table->boolean('consented');
                $table->text('disclosure');
                $table->string('capture_method', 20);
                $table->unsignedBigInteger('recorded_by')->nullable();
                $table->timestamp('recorded_at');
                $table->foreign('organization_id')
                    ->references('id')
                    ->on('organizations')
                    ->cascadeOnDelete();
                $table->foreign('recorded_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->index(
                    ['organization_id', 'customer_num', 'recorded_at'],
                    'spa_client_consents_org_client_time',
                );
            });
        }

        PermissionMatrixService::ensureRegistryPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('spa_client_consents');
        Schema::dropIfExists('spa_client_care_history');
    }
};
