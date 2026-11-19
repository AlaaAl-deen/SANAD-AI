<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('care_invitations', function (Blueprint $table): void {
            $table->string('request_direction', 32)->default('invitation')->after('invitee_user_id');
            $table->unsignedBigInteger('responded_by_user_id')->nullable()->after('responded_at');
            $table->index(['patient_profile_id', 'request_direction', 'status'], 'care_requests_patient_direction_status_index');
            $table->foreign('responded_by_user_id', 'care_invitations_responded_by_foreign')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        // Request direction and approver attribution are required to preserve the meaning of WP-03 history.
        if (DB::table('care_invitations')->where('request_direction', 'caregiver_request')->exists()) {
            throw new RuntimeException('Cannot roll back caregiver-request metadata while caregiver-request history exists.');
        }

        Schema::table('care_invitations', function (Blueprint $table): void {
            if (DB::connection()->getDriverName() === 'sqlite') {
                $table->dropForeign(['responded_by_user_id']);
            } else {
                $table->dropForeign('care_invitations_responded_by_foreign');
            }
            $table->dropIndex('care_requests_patient_direction_status_index');
            $table->dropColumn(['request_direction', 'responded_by_user_id']);
        });
    }
};
