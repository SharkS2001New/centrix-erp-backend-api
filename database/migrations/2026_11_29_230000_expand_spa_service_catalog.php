<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spa_services', function (Blueprint $table) {
            $table->decimal('commission_percent', 5, 2)->default(0);
            $table->boolean('combo')->default(false);
            $table->json('staff_ids')->nullable();
            $table->text('image_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('spa_services', function (Blueprint $table) {
            $table->dropColumn(['commission_percent', 'combo', 'staff_ids', 'image_url']);
        });
    }
};
