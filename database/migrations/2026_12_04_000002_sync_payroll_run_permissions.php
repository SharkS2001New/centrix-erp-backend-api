<?php

use App\Services\Erp\PermissionMatrixService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        PermissionMatrixService::ensureRegistryPermissions();
    }

    public function down(): void
    {
        // Permission rows may have been assigned to roles after this migration ran.
    }
};
