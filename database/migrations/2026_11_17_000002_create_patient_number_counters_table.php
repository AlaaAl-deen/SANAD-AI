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
        // Existing reservations must survive a WP06 schema rollback/reapply.
        if (Schema::hasTable('patient_number_counters')) {
            return;
        }

        Schema::create('patient_number_counters', function (Blueprint $table): void {
            $table->engine = 'InnoDB';

            $table->id();
            $table->string('sequence_name')->unique('patient_number_counters_sequence_name_unique');
            $table->unsignedBigInteger('last_issued_number');
            $table->timestamp('created_at')->nullable(false);
            $table->timestamp('updated_at')->nullable(false);
        });

        $now = Carbon::now('UTC');
        DB::table('patient_number_counters')->insert([
            'sequence_name' => 'patient',
            'last_issued_number' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        // This table is the durable record that prevents committed numbers from being reused.
    }
};
