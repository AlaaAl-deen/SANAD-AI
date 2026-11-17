<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personal_profile_role_selections', function (Blueprint $table): void {
            $table->engine = 'InnoDB';

            $table->id();
            $table->unsignedBigInteger('personal_profile_id');
            $table->string('role', 16);
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);

            $table->unique(
                ['personal_profile_id', 'role'],
                'personal_profile_role_selections_profile_role_unique',
            );
            $table->foreign('personal_profile_id', 'personal_profile_role_selections_profile_foreign')
                ->references('id')
                ->on('personal_profiles')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_profile_role_selections');
    }
};
