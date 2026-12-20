<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_laborers', function (Blueprint $table): void {
            $table->boolean('is_org_wide')->default(false)->after('is_active');
        });

        DB::table('service_laborers as laborers')
            ->whereRaw(
                '(SELECT COUNT(*) FROM branches WHERE branches.organization_id = laborers.organization_id) = (SELECT COUNT(*) FROM service_laborer_branches AS assignments WHERE assignments.service_laborer_id = laborers.id AND assignments.organization_id = laborers.organization_id)',
            )
            ->update(['is_org_wide' => true]);
    }

    public function down(): void
    {
        Schema::table('service_laborers', function (Blueprint $table): void {
            $table->dropColumn('is_org_wide');
        });
    }
};
