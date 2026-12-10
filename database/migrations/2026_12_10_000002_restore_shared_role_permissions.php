<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mobile_role_permissions')) {
            return;
        }

        DB::table('mobile_role_permissions')
            ->orderBy('role_id')
            ->chunk(500, function ($permissions) {
                DB::table('role_permissions')->insertOrIgnore(
                    $permissions->map(fn ($permission) => [
                        'role_id' => $permission->role_id,
                        'permission_id' => $permission->permission_id,
                    ])->all(),
                );
            });

        Schema::drop('mobile_role_permissions');
    }

    public function down(): void
    {
        if (! Schema::hasTable('mobile_role_permissions')) {
            Schema::create('mobile_role_permissions', function (Blueprint $table) {
                $table->integer('role_id');
                $table->integer('permission_id');
                $table->primary(['role_id', 'permission_id']);
                $table->foreign('role_id')->references('id')->on('roles')->cascadeOnDelete();
                $table->foreign('permission_id')->references('id')->on('permissions')->cascadeOnDelete();
            });
        }

        $mobilePermissionIds = DB::table('permissions')
            ->where(function ($query) {
                $query->where('permission_code', 'like', 'centrix_as_mobile.%')
                    ->orWhere('permission_code', 'like', 'intermediary_stock.%');
            })
            ->select('id');

        DB::table('role_permissions')
            ->whereIn('permission_id', $mobilePermissionIds)
            ->orderBy('role_id')
            ->chunk(500, function ($permissions) {
                DB::table('mobile_role_permissions')->insertOrIgnore(
                    $permissions->map(fn ($permission) => [
                        'role_id' => $permission->role_id,
                        'permission_id' => $permission->permission_id,
                    ])->all(),
                );
            });

        DB::table('role_permissions')
            ->whereIn('permission_id', $mobilePermissionIds)
            ->delete();
    }
};
