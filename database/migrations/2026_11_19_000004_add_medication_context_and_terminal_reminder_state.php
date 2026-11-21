<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dose_occurrences', function (Blueprint $table): void {
            $table->string('medication_name_snapshot', 255)->nullable();
            $table->string('medication_strength_snapshot', 120)->nullable();
            $table->decimal('dosage_value_snapshot', 12, 4)->nullable();
            $table->string('dosage_unit_snapshot', 40)->nullable();
            $table->string('route_snapshot', 20)->nullable();
        });

        DB::table('dose_reminders')
            ->whereIn('status', ['PENDING', 'FAILED'])
            ->where('attempts', '>=', (int) config('medication_adherence.reminder_max_attempts', 10))
            ->update(['status' => 'EXHAUSTED']);
    }

    public function down(): void
    {
        DB::table('dose_reminders')->where('status', 'EXHAUSTED')->update(['status' => 'FAILED']);
        Schema::table('dose_occurrences', function (Blueprint $table): void {
            $table->dropColumn([
                'medication_name_snapshot', 'medication_strength_snapshot', 'dosage_value_snapshot',
                'dosage_unit_snapshot', 'route_snapshot',
            ]);
        });
    }
};
