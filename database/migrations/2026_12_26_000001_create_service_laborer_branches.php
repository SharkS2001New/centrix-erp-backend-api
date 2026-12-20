<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_laborer_branches', function (Blueprint $table): void {
            $table->unsignedBigInteger('service_laborer_id');
            $table->unsignedInteger('organization_id');
            $table->unsignedInteger('branch_id');
            $table->unique(
                ['service_laborer_id', 'branch_id'],
                'service_laborer_branch_unique',
            );
            $table->index(
                ['organization_id', 'branch_id', 'service_laborer_id'],
                'service_laborer_branch_scope_idx',
            );
        });

        DB::table('service_laborers as laborers')
            ->join('branches', 'branches.organization_id', '=', 'laborers.organization_id')
            ->select([
                'laborers.id as service_laborer_id',
                'laborers.organization_id',
                'branches.id as branch_id',
            ])
            ->orderBy('laborers.id')
            ->chunk(1000, function ($rows): void {
                DB::table('service_laborer_branches')->insertOrIgnore(
                    $rows->map(fn ($row) => (array) $row)->all(),
                );
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_laborer_branches');
    }
};
