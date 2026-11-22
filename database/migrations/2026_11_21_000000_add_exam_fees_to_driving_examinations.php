<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_exam_settings', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_exam_settings', 'theory_fee')) {
                $table->decimal('theory_fee', 10, 2)->default(0);
            }
            if (! Schema::hasColumn('driving_exam_settings', 'practical_fee')) {
                $table->decimal('practical_fee', 10, 2)->default(0);
            }
            if (! Schema::hasColumn('driving_exam_settings', 'mock_fee')) {
                $table->decimal('mock_fee', 10, 2)->default(0);
            }
        });

        Schema::table('driving_exam_bookings', function (Blueprint $table) {
            if (! Schema::hasColumn('driving_exam_bookings', 'fee_amount')) {
                $table->decimal('fee_amount', 10, 2)->default(0);
            }
            if (! Schema::hasColumn('driving_exam_bookings', 'invoice_id')) {
                $table->unsignedBigInteger('invoice_id')->nullable()->index();
                $table->foreign('invoice_id')->references('id')->on('driving_invoices')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('driving_exam_bookings', function (Blueprint $table) {
            if (Schema::hasColumn('driving_exam_bookings', 'invoice_id')) {
                $table->dropForeign(['invoice_id']);
                $table->dropColumn('invoice_id');
            }
            if (Schema::hasColumn('driving_exam_bookings', 'fee_amount')) {
                $table->dropColumn('fee_amount');
            }
        });

        Schema::table('driving_exam_settings', function (Blueprint $table) {
            foreach (['theory_fee', 'practical_fee', 'mock_fee'] as $column) {
                if (Schema::hasColumn('driving_exam_settings', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
