<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'status')) {
            return;
        }

        if (DB::table('users')->exists()) {
            throw new RuntimeException('Refusing to assign account status to existing users without an approved backfill.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->enum('status', ['active', 'inactive', 'suspended'])->default('active')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'status')) {
            return;
        }

        if (DB::table('users')->whereIn('status', ['inactive', 'suspended'])->exists()) {
            throw new RuntimeException('Cannot remove account statuses after inactive or suspended accounts exist.');
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
    }
};
