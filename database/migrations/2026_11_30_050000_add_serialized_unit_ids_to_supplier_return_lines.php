<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('supplier_return_document_lines')
            && ! Schema::hasColumn('supplier_return_document_lines', 'serialized_unit_ids')) {
            Schema::table('supplier_return_document_lines', function (Blueprint $table) {
                $table->json('serialized_unit_ids')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('supplier_return_document_lines')
            && Schema::hasColumn('supplier_return_document_lines', 'serialized_unit_ids')) {
            Schema::table('supplier_return_document_lines', function (Blueprint $table) {
                $table->dropColumn('serialized_unit_ids');
            });
        }
    }
};
