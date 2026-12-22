<?php

use App\Services\Erp\PermissionMatrixService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('spa_services')) {
            Schema::create('spa_services', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id');
            $table->string('name');
            $table->string('category', 100)->default('General');
            $table->text('description')->nullable();
            $table->decimal('price', 14, 2)->default(0);
            $table->unsignedSmallInteger('duration_minutes')->default(60);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'branch_id', 'name']);
            $table->index(['organization_id', 'branch_id', 'active'], 'spa_service_org_branch_active');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('spa_resources')) {
            Schema::create('spa_resources', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id');
            $table->string('name');
            $table->string('type', 40)->default('chair');
            $table->text('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->unique(['organization_id', 'branch_id', 'name']);
            $table->index(['organization_id', 'branch_id', 'type', 'status'], 'spa_resource_org_branch_type_status');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            });
        }

        if (! Schema::hasTable('spa_appointments')) {
            Schema::create('spa_appointments', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id');
            $table->foreignId('service_id')->constrained('spa_services')->restrictOnDelete();
            $table->foreignId('resource_id')->nullable()->constrained('spa_resources')->restrictOnDelete();
            $table->integer('staff_id')->nullable();
            $table->string('customer_name');
            $table->string('customer_phone', 40)->nullable();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 20)->default('scheduled');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'branch_id', 'starts_at', 'status'], 'spa_appt_org_branch_time_status');
            $table->index(['organization_id', 'branch_id', 'resource_id', 'starts_at', 'ends_at'], 'spa_appt_org_branch_resource_time');
            $table->index(['organization_id', 'branch_id', 'staff_id', 'starts_at', 'ends_at'], 'spa_appt_org_branch_staff_time');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('staff_id')->references('id')->on('employees')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('spa_queue_entries')) {
            Schema::create('spa_queue_entries', function (Blueprint $table) {
            $table->id();
            $table->integer('organization_id');
            $table->integer('branch_id');
            $table->foreignId('appointment_id')->nullable()->constrained('spa_appointments')->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained('spa_services')->restrictOnDelete();
            $table->foreignId('resource_id')->nullable()->constrained('spa_resources')->restrictOnDelete();
            $table->integer('staff_id')->nullable();
            $table->string('queue_number', 40);
            $table->string('customer_name');
            $table->string('customer_phone', 40)->nullable();
            $table->dateTime('arrived_at');
            $table->string('status', 20)->default('waiting');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'branch_id', 'queue_number']);
            $table->index(['organization_id', 'branch_id', 'status', 'arrived_at'], 'spa_queue_org_branch_status_time');
            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->cascadeOnDelete();
            $table->foreign('staff_id')->references('id')->on('employees')->nullOnDelete();
            });
        }

        PermissionMatrixService::ensureRegistryPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('spa_queue_entries');
        Schema::dropIfExists('spa_appointments');
        Schema::dropIfExists('spa_resources');
        Schema::dropIfExists('spa_services');
        DB::table('permissions')->where('module', 'spa')->delete();
    }
};
