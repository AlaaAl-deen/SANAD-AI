<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = Carbon::now('UTC');

        DB::table('permissions')->insertOrIgnore([
            'name' => 'audit.history.view',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $permissionId = DB::table('permissions')->where('name', 'audit.history.view')->value('id');

            if ($permissionId !== null) {
                DB::table('role_permissions')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('id', $permissionId)->delete();
            }
        });
    }
};
