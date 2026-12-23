<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_material_takes')) {
            Schema::create('service_material_takes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('organization_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->unsignedBigInteger('sale_id')->index();
                $table->unsignedBigInteger('sale_item_id')->nullable()->index();
                $table->unsignedInteger('line_no')->nullable();
                $table->string('service_name', 200);
                $table->string('customer_name', 200)->nullable();
                $table->string('item_name', 200);
                $table->decimal('quantity', 16, 4);
                $table->decimal('amount', 16, 2);
                $table->decimal('paid_amount', 16, 2)->default(0);
                $table->boolean('is_paid')->default(true);
                $table->unsignedBigInteger('supplier_id')->nullable()->index();
                $table->boolean('taken_by_casuals')->default(false);
                $table->string('taken_by_name', 120)->nullable();
                $table->date('taken_on')->index();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('service_laborer_earnings')
            && ! Schema::hasColumn('service_laborer_earnings', 'customer_name')) {
            Schema::table('service_laborer_earnings', function (Blueprint $table): void {
                $table->string('customer_name', 200)->nullable()->after('description');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_material_takes');

        if (Schema::hasTable('service_laborer_earnings')
            && Schema::hasColumn('service_laborer_earnings', 'customer_name')) {
            Schema::table('service_laborer_earnings', function (Blueprint $table): void {
                $table->dropColumn('customer_name');
            });
        }
    }
};
