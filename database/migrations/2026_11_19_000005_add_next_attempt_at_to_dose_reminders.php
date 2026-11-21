<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dose_reminders', function (Blueprint $table): void {
            $table->timestamp('next_attempt_at')->nullable()->index();
        });

        DB::table('dose_reminders')->where('status', 'FAILED')->update([
            'next_attempt_at' => DB::raw('COALESCE(updated_at, created_at)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('dose_reminders', function (Blueprint $table): void {
            $table->dropIndex('dose_reminders_next_attempt_at_index');
            $table->dropColumn('next_attempt_at');
        });
    }
};
