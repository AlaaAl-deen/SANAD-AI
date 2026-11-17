<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_profiles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';

            $table->id();
            $table->unsignedBigInteger('personal_profile_id');
            $table->string('patient_number', 10);
            $table->unsignedBigInteger('created_by_user_id');
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);

            $table->unique('personal_profile_id', 'patient_profiles_personal_profile_id_unique');
            $table->unique('patient_number', 'patient_profiles_patient_number_unique');
            $table->index('created_by_user_id', 'patient_profiles_created_by_user_id_index');

            $table->foreign('personal_profile_id', 'patient_profiles_personal_profile_id_foreign')
                ->references('id')
                ->on('personal_profiles')
                ->restrictOnDelete();
            $table->foreign('created_by_user_id', 'patient_profiles_created_by_user_id_foreign')
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_profiles');
    }
};
