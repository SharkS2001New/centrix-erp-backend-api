<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_sizes')) {
            return;
        }

        Schema::create('product_sizes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id');
            $table->string('size_label', 40);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['organization_id', 'sort_order', 'size_label'], 'product_sizes_org_sort_idx');
            $table->index(['organization_id', 'size_label'], 'product_sizes_org_label_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_sizes');
    }
};
