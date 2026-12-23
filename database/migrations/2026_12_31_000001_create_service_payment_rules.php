<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('service_payment_rules')) {
            Schema::create('service_payment_rules', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('organization_id');
                $table->string('product_code', 200);
                $table->string('calc_type', 20);
                $table->string('unit_label', 40)->nullable();
                $table->boolean('pay_now')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['organization_id', 'product_code'], 'service_payment_rules_org_product_unique');
                $table->index(['organization_id', 'is_active'], 'service_payment_rules_org_active_idx');
            });
        }

        if (! Schema::hasTable('service_payment_rule_lines')) {
            Schema::create('service_payment_rule_lines', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('rule_id');
                $table->unsignedBigInteger('level_id')->nullable();
                $table->decimal('min_price', 15, 2)->nullable();
                $table->decimal('max_price', 15, 2)->nullable();
                $table->decimal('amount', 15, 2);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
                $table->index(['rule_id', 'sort_order'], 'service_payment_rule_lines_rule_sort_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('service_payment_rule_lines');
        Schema::dropIfExists('service_payment_rules');
    }
};
