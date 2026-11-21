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
            $table->string('recipient_snapshot_state', 24)->default('UNRESOLVED');
        });

        DB::table('dose_reminders')
            ->whereNull('recipient_account_id')
            ->where('attempts', '>', 0)
            ->whereIn('status', ['PENDING', 'FAILED'])
            ->update(['recipient_snapshot_state' => 'LEGACY_UNKNOWN']);
    }

    public function down(): void
    {
        Schema::table('dose_reminders', function (Blueprint $table): void {
            $table->dropColumn('recipient_snapshot_state');
        });
    }
};
