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
        Schema::create('roles', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 100)->unique('roles_name_unique');
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);
        });

        Schema::create('permissions', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->string('name', 120)->unique('permissions_name_unique');
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);
        });

        $now = Carbon::now('UTC');
        DB::table('permissions')->insert(array_map(
            static fn (string $name): array => [
                'name' => $name,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'usermanagement.personal_profiles.view_any',
                'usermanagement.patient_profiles.view_any',
                'usermanagement.caregiver_profiles.view_any',
                'usermanagement.profile_phone_numbers.delete',
            ],
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
