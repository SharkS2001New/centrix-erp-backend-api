<?php

use App\Services\Erp\PermissionMatrixService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('spa_client_care_history')) {
            Schema::create('spa_client_care_history', function (Blueprint $table) {
                $table->id();
                $table->integer('organization_id');
                $table->unsignedBigInteger('customer_num');
                $table->text('formula')->nullable();
                $table->text('allergies')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('patch_tested_at')->nullable();
                $table->integer('recorded_by')->nullable();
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
                $table->integer('organization_id');
                $table->unsignedBigInteger('customer_num');
                $table->string('consent_type', 40);
                $table->boolean('consented');
                $table->text('disclosure');
                $table->string('capture_method', 20);
                $table->integer('recorded_by')->nullable();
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

        // Repair existing MySQL tables created with mismatched key types.
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            foreach ([
                'spa_client_care_history' => [
                    'spa_client_care_history_organization_id_foreign',
                    'spa_client_care_history_recorded_by_foreign',
                ],
                'spa_client_consents' => [
                    'spa_client_consents_organization_id_foreign',
                    'spa_client_consents_recorded_by_foreign',
                ],
            ] as $tableName => $foreignKeys) {
                if (! Schema::hasTable($tableName)) {
                    continue;
                }
                foreach ($foreignKeys as $foreignKey) {
                    try {
                        DB::statement("ALTER TABLE `{$tableName}` DROP FOREIGN KEY `{$foreignKey}`");
                    } catch (Throwable) {
                        // The constraint may already be absent.
                    }
                }
                Schema::table($tableName, function (Blueprint $table) {
                    $table->integer('organization_id')->change();
                    $table->integer('recorded_by')->nullable()->change();
                });
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->foreign('organization_id')
                        ->references('id')
                        ->on('organizations')
                        ->cascadeOnDelete();
                    $table->foreign('recorded_by')
                        ->references('id')
                        ->on('users')
                        ->nullOnDelete();
                });
            }
        }

        PermissionMatrixService::ensureRegistryPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('spa_client_consents');
        Schema::dropIfExists('spa_client_care_history');
    }
};
