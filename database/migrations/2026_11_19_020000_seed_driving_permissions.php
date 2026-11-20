<?php

use App\Services\Erp\PermissionMatrixService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The driving-school application now owns its own access catalogue.
        PermissionMatrixService::ensureRegistryPermissions();
    }

    public function down(): void
    {
        DB::table('permissions')->where('module', 'driving')->delete();
    }
};
