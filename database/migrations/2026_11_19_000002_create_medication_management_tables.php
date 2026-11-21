<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patient_medications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patient_profiles')->restrictOnDelete();
            $table->string('medication_name', 255);
            $table->string('strength', 120)->nullable();
            $table->decimal('dosage_value', 12, 4);
            $table->string('dosage_unit', 40);
            $table->string('route', 20);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('prescription_source', 20);
            $table->string('prescription_source_details', 255)->nullable();
            $table->text('instructions')->nullable();
            $table->string('status', 20)->default('ACTIVE');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['patient_id', 'status', 'id'], 'patient_medications_patient_status_index');
        });

        Schema::create('medication_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_medication_id')->unique()->constrained('patient_medications')->restrictOnDelete();
            $table->string('frequency_type', 24);
            $table->unsignedSmallInteger('frequency_interval')->nullable();
            $table->json('scheduled_times');
            $table->json('scheduled_days')->nullable();
            $table->string('timezone', 64);
            $table->date('effective_start_date');
            $table->date('effective_end_date')->nullable();
            $table->timestamps();
            $table->index(['effective_start_date', 'effective_end_date'], 'medication_schedules_effective_index');
        });

        Schema::create('medication_change_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_medication_id')->constrained('patient_medications')->restrictOnDelete();
            $table->foreignId('actor_user_id')->constrained('users')->restrictOnDelete();
            $table->string('change_type', 32);
            $table->json('previous_values')->nullable();
            $table->json('new_values');
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at');
            $table->index(['patient_medication_id', 'created_at'], 'medication_changes_history_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medication_change_histories');
        Schema::dropIfExists('medication_schedules');
        Schema::dropIfExists('patient_medications');
    }
};
