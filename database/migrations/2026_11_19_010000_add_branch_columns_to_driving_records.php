<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('driving_assessments', function (Blueprint $table) {
            $table->integer('branch_id')->nullable()->after('organization_id')->index();
        });
        Schema::table('driving_payments', function (Blueprint $table) {
            $table->integer('branch_id')->nullable()->after('organization_id')->index();
        });
        Schema::table('driving_refunds', function (Blueprint $table) {
            $table->integer('branch_id')->nullable()->after('organization_id')->index();
        });
        Schema::table('driving_notifications', function (Blueprint $table) {
            $table->integer('branch_id')->nullable()->after('organization_id')->index();
        });
        Schema::table('driving_vehicle_services', function (Blueprint $table) {
            $table->integer('branch_id')->nullable()->after('organization_id')->index();
        });

        $this->backfill('driving_assessments', 'student_id', 'driving_students', 'branch_id');
        $this->backfill('driving_payments', 'invoice_id', 'driving_invoices', 'branch_id');
        $this->backfill('driving_notifications', 'student_id', 'driving_students', 'branch_id');
        $this->backfill('driving_vehicle_services', 'vehicle_id', 'driving_vehicles', 'branch_id');
        $this->backfillRefunds();
    }

    public function down(): void
    {
        Schema::table('driving_assessments', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
        Schema::table('driving_payments', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
        Schema::table('driving_refunds', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
        Schema::table('driving_notifications', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
        Schema::table('driving_vehicle_services', function (Blueprint $table) {
            $table->dropColumn('branch_id');
        });
    }

    private function backfill(string $table, string $ownerColumn, string $ownerTable, string $branchColumn): void
    {
        DB::table($table)->whereNull($branchColumn)->orderBy('id')->chunkById(500, function ($rows) use ($table, $ownerColumn, $ownerTable, $branchColumn) {
            $ids = $rows->pluck($ownerColumn)->filter()->unique()->values()->all();
            if ($ids === []) {
                return;
            }
            $branches = DB::table($ownerTable)->whereIn('id', $ids)->pluck($branchColumn, 'id');
            foreach ($rows as $row) {
                $branchId = $branches[$row->{$ownerColumn}] ?? null;
                if ($branchId !== null) {
                    DB::table($table)->where('id', $row->id)->update([$branchColumn => $branchId]);
                }
            }
        });
    }

    private function backfillRefunds(): void
    {
        DB::table('driving_refunds')->whereNull('branch_id')->orderBy('id')->chunkById(500, function ($rows) {
            $paymentIds = $rows->pluck('payment_id')->filter()->unique()->values()->all();
            if ($paymentIds === []) {
                return;
            }
            $invoiceIds = DB::table('driving_payments')->whereIn('id', $paymentIds)->pluck('invoice_id', 'id');
            $branches = DB::table('driving_invoices')
                ->whereIn('id', $invoiceIds->filter()->unique()->values()->all())
                ->pluck('branch_id', 'id');
            foreach ($rows as $row) {
                $invoiceId = $invoiceIds[$row->payment_id] ?? null;
                $branchId = $invoiceId !== null ? ($branches[$invoiceId] ?? null) : null;
                if ($branchId !== null) {
                    DB::table('driving_refunds')->where('id', $row->id)->update(['branch_id' => $branchId]);
                }
            }
        });
    }
};
