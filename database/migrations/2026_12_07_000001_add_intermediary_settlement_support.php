<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'intermediary_wholesale_price')) {
            Schema::table('products', function (Blueprint $table) {
                $table->decimal('intermediary_wholesale_price', 14, 2)
                    ->nullable()
                    ->after('unit_price');
            });
        }

        if (! Schema::hasTable('intermediary_sale_settlement_snapshots')) {
            Schema::create('intermediary_sale_settlement_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sale_id')->unique();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('intermediary_user_id');
            $table->decimal('retail_sales_total', 14, 2);
            $table->decimal('wholesale_total', 14, 2);
            $table->decimal('cost_total', 14, 2);
            $table->timestamps();
            $table->index(
                ['organization_id', 'branch_id', 'intermediary_user_id'],
                'intermediary_sale_settlement_scope_idx',
            );
            });
        }

        if (! Schema::hasTable('intermediary_remittances')) {
            Schema::create('intermediary_remittances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->unsignedBigInteger('branch_id');
            $table->unsignedBigInteger('intermediary_user_id');
            $table->decimal('amount', 14, 2);
            $table->string('reference', 100)->nullable();
            $table->text('note')->nullable();
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->index(
                ['organization_id', 'branch_id', 'intermediary_user_id', 'created_at'],
                'intermediary_remittance_scope_idx',
            );
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('intermediary_remittances');
        Schema::dropIfExists('intermediary_sale_settlement_snapshots');

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('intermediary_wholesale_price');
        });
    }
};
