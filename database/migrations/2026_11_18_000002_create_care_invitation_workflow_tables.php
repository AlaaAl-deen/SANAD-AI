<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('care_connection_pairs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('patient_profile_id');
            $table->unsignedBigInteger('caregiver_user_id');
            $table->string('pending_request_direction', 32)->nullable();
            $table->unsignedBigInteger('pending_request_id')->nullable();
            $table->timestamp('pending_expires_at')->nullable();
            $table->timestamps();
            $table->unique(['patient_profile_id', 'caregiver_user_id'], 'care_connection_pairs_pair_unique');
            $table->foreign('patient_profile_id', 'care_connection_pairs_patient_foreign')
                ->references('id')->on('patient_profiles')->restrictOnDelete();
            $table->foreign('caregiver_user_id', 'care_connection_pairs_caregiver_foreign')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('care_invitations', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('patient_profile_id');
            $table->unsignedBigInteger('inviter_user_id');
            $table->unsignedBigInteger('invitee_user_id');
            $table->string('status', 20);
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->string('rejection_reason', 500)->nullable();
            $table->timestamps();
            $table->index(['patient_profile_id', 'status'], 'care_invitations_patient_status_index');
            $table->index(['invitee_user_id', 'status', 'expires_at'], 'care_invitations_invitee_status_index');
            $table->foreign('patient_profile_id', 'care_invitations_patient_foreign')
                ->references('id')->on('patient_profiles')->restrictOnDelete();
            $table->foreign('inviter_user_id', 'care_invitations_inviter_foreign')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('invitee_user_id', 'care_invitations_invitee_foreign')
                ->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('care_invitation_permissions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('care_invitation_id');
            $table->string('permission_group', 64);
            $table->unique(['care_invitation_id', 'permission_group'], 'care_invitation_permissions_unique');
            $table->foreign('care_invitation_id', 'care_invitation_permissions_invitation_foreign')
                ->references('id')->on('care_invitations')->restrictOnDelete();
        });

        Schema::create('care_relationships', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('patient_profile_id');
            $table->unsignedBigInteger('caregiver_user_id');
            $table->unsignedBigInteger('source_invitation_id')->nullable()->unique('care_relationships_source_invitation_unique');
            $table->string('status', 20);
            $table->timestamp('activated_at');
            $table->timestamps();
            $table->unique(['patient_profile_id', 'caregiver_user_id'], 'care_relationships_pair_unique');
            $table->foreign('patient_profile_id', 'care_relationships_patient_foreign')
                ->references('id')->on('patient_profiles')->restrictOnDelete();
            $table->foreign('caregiver_user_id', 'care_relationships_caregiver_foreign')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('source_invitation_id', 'care_relationships_invitation_foreign')
                ->references('id')->on('care_invitations')->restrictOnDelete();
        });

        Schema::create('care_relationship_permissions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('care_relationship_id');
            $table->string('permission_group', 64);
            $table->unique(['care_relationship_id', 'permission_group'], 'care_relationship_permissions_unique');
            $table->foreign('care_relationship_id', 'care_relationship_permissions_relationship_foreign')
                ->references('id')->on('care_relationships')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('care_relationship_permissions');
        Schema::dropIfExists('care_relationships');
        Schema::dropIfExists('care_invitation_permissions');
        Schema::dropIfExists('care_invitations');
        Schema::dropIfExists('care_connection_pairs');
    }
};
