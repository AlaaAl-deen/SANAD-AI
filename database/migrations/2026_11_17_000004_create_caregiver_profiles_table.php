<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caregiver_profiles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';

            $table->id();
            $table->unsignedBigInteger('personal_profile_id');
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);

            $table->unique('personal_profile_id', 'caregiver_profiles_personal_profile_id_unique');
            $table->foreign('personal_profile_id', 'caregiver_profiles_personal_profile_id_foreign')
                ->references('id')
                ->on('personal_profiles')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('caregiver_profiles');
    }
};
