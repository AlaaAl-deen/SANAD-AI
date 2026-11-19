<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep the patient foreign key indexed before removing the composite unique index.
        Schema::table('care_relationships', function (Blueprint $table): void {
            $table->index('patient_profile_id', 'care_relationships_patient_fk_index');
        });

        Schema::table('care_relationships', function (Blueprint $table): void {
            $table->dropUnique('care_relationships_pair_unique');
        });

        Schema::table('care_relationships', function (Blueprint $table): void {
            $table->timestamp('terminated_at')->nullable()->after('activated_at');
            $table->unsignedBigInteger('terminated_by_user_id')->nullable()->after('terminated_at');
            $table->index(['patient_profile_id', 'caregiver_user_id', 'status'], 'care_relationships_pair_status_index');
            $table->foreign('terminated_by_user_id', 'care_relationships_terminated_by_foreign')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('care_relationships')->where('status', 'TERMINATED')->exists()) {
            throw new RuntimeException('Cannot roll back relationship termination metadata while terminated relationship history exists.');
        }

        if (DB::table('care_relationships')->select('patient_profile_id', 'caregiver_user_id')
            ->groupBy('patient_profile_id', 'caregiver_user_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Cannot restore one-relationship-per-pair uniqueness while relationship history contains repeated pairs.');
        }

        Schema::table('care_relationships', function (Blueprint $table): void {
            $table->unique(['patient_profile_id', 'caregiver_user_id'], 'care_relationships_pair_unique');
        });

        Schema::table('care_relationships', function (Blueprint $table): void {
            if (DB::connection()->getDriverName() === 'sqlite') {
                $table->dropForeign(['terminated_by_user_id']);
            } else {
                $table->dropForeign('care_relationships_terminated_by_foreign');
            }
            $table->dropIndex('care_relationships_pair_status_index');
            $table->dropIndex('care_relationships_patient_fk_index');
            $table->dropColumn(['terminated_at', 'terminated_by_user_id']);
        });
    }
};
