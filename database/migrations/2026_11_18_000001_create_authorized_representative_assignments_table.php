<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('authorized_representative_assignments', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('patient_profile_id');
            $table->unsignedBigInteger('representative_user_id');
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->timestamp('assigned_at');
            $table->timestamps();

            $table->unique('patient_profile_id', 'care_network_rep_patient_unique');
            $table->index('representative_user_id', 'care_network_rep_user_index');

            $table->foreign('patient_profile_id', 'care_network_rep_patient_foreign')
                ->references('id')->on('patient_profiles')->restrictOnDelete();
            $table->foreign('representative_user_id', 'care_network_rep_user_foreign')
                ->references('id')->on('users')->restrictOnDelete();
            $table->foreign('assigned_by_user_id', 'care_network_rep_assigned_by_foreign')
                ->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('authorized_representative_assignments');
    }
};
