<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Speeds ProductSize destroy "in use" checks and any org-scoped size_label lookups.
 * Additive only — does not change row contents or API contracts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasColumn('products', 'size_label')) {
            return;
        }

        if (Schema::hasIndex('products', 'products_org_size_label_idx')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->index(['organization_id', 'size_label'], 'products_org_size_label_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        if (! Schema::hasIndex('products', 'products_org_size_label_idx')) {
            return;
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_org_size_label_idx');
        });
    }
};
