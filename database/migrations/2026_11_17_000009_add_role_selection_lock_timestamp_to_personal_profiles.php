<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personal_profiles', function (Blueprint $table): void {
            $table->timestamp('role_selection_locked_at')->nullable();
        });

        $now = Carbon::now('UTC');
        DB::table('personal_profiles')
            ->where(function ($query): void {
                $query->where('profile_completion_status', 'complete')
                    ->orWhereExists(function ($patients): void {
                        $patients->selectRaw('1')
                            ->from('patient_profiles')
                            ->whereColumn('patient_profiles.personal_profile_id', 'personal_profiles.id');
                    })
                    ->orWhereExists(function ($caregivers): void {
                        $caregivers->selectRaw('1')
                            ->from('caregiver_profiles')
                            ->whereColumn('caregiver_profiles.personal_profile_id', 'personal_profiles.id');
                    });
            })
            ->update(['role_selection_locked_at' => $now]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('personal_profiles', 'role_selection_locked_at')) {
            Schema::table('personal_profiles', function (Blueprint $table): void {
                $table->dropColumn('role_selection_locked_at');
            });
        }
    }
};
