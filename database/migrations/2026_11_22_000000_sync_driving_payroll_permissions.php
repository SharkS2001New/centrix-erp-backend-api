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
        // Registry permissions may have been assigned after this migration ran.
    }
};
