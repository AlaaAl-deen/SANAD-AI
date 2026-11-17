<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('profile_phone_numbers', function (Blueprint $table): void {
            $table->engine = 'InnoDB';

            $table->id();
            $table->unsignedBigInteger('personal_profile_id');
            $table->string('phone_number', 32);
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);

            $table->index('personal_profile_id', 'profile_phone_numbers_personal_profile_id_index');
            $table->unique(
                ['personal_profile_id', 'phone_number'],
                'profile_phone_numbers_profile_phone_unique',
            );
            $table->foreign('personal_profile_id', 'profile_phone_numbers_personal_profile_id_foreign')
                ->references('id')
                ->on('personal_profiles')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_phone_numbers');
    }
};
