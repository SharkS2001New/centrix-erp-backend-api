<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_attribute_definitions')) {
            Schema::create('product_attribute_definitions', function (Blueprint $table): void {
                $table->id();
                $table->integer('organization_id');
                $table->integer('branch_id');
                $table->string('attribute_key', 48);
                $table->string('label', 64);
                $table->string('value_type', 16)->default('text');
                $table->boolean('enabled')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(
                    ['organization_id', 'branch_id', 'attribute_key'],
                    'product_attribute_definition_org_branch_key_unique',
                );
                $table->index(
                    ['organization_id', 'branch_id', 'enabled', 'sort_order'],
                    'product_attribute_definition_branch_enabled_order_idx',
                );
                $table->foreign('organization_id')
                    ->references('id')
                    ->on('organizations')
                    ->cascadeOnDelete();
                $table->foreign('branch_id')
                    ->references('id')
                    ->on('branches')
                    ->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('products') && ! Schema::hasColumn('products', 'extra_attributes')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->json('extra_attributes')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Retain additive product attribute fields on rollback to avoid data loss.
    }
};
