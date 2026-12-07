<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('organizations') && ! Schema::hasColumn('organizations', 'product_catalogue_mode')) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->string('product_catalogue_mode', 20)->default('standard')->after('business_category');
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'style_code')) {
                    $table->string('style_code', 80)->nullable()->after('product_name');
                }
                if (! Schema::hasColumn('products', 'size_label')) {
                    $table->string('size_label', 40)->nullable()->after('style_code');
                }
            });

            if (
                Schema::hasColumn('products', 'style_code')
                && ! Schema::hasIndex('products', 'products_org_style_code_idx')
            ) {
                Schema::table('products', function (Blueprint $table) {
                    $table->index(['organization_id', 'style_code'], 'products_org_style_code_idx');
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products')) {
            if (Schema::hasIndex('products', 'products_org_style_code_idx')) {
                Schema::table('products', function (Blueprint $table) {
                    $table->dropIndex('products_org_style_code_idx');
                });
            }
            Schema::table('products', function (Blueprint $table) {
                $drop = [];
                if (Schema::hasColumn('products', 'size_label')) {
                    $drop[] = 'size_label';
                }
                if (Schema::hasColumn('products', 'style_code')) {
                    $drop[] = 'style_code';
                }
                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        if (Schema::hasTable('organizations') && Schema::hasColumn('organizations', 'product_catalogue_mode')) {
            Schema::table('organizations', function (Blueprint $table) {
                $table->dropColumn('product_catalogue_mode');
            });
        }
    }
};
