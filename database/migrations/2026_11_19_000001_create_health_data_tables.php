<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_pressure_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patient_profiles')->restrictOnDelete();
            $table->unsignedSmallInteger('systolic');
            $table->unsignedSmallInteger('diastolic');
            $table->unsignedSmallInteger('pulse')->nullable();
            $table->string('unit', 8)->default('mmHg');
            $table->dateTime('measured_at');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['patient_id', 'measured_at'], 'bp_patient_measured_index');
        });

        Schema::create('blood_glucose_readings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_id')->constrained('patient_profiles')->restrictOnDelete();
            $table->decimal('value', 8, 3);
            $table->string('unit', 10);
            $table->string('context', 20)->default('unspecified');
            $table->dateTime('measured_at');
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['patient_id', 'measured_at'], 'glucose_patient_measured_index');
        });

        Schema::create('health_reading_corrections', function (Blueprint $table): void {
            $table->id();
            $table->string('reading_type', 32);
            $table->unsignedBigInteger('reading_id');
            $table->foreignId('blood_pressure_reading_id')->nullable()->constrained('blood_pressure_readings')->restrictOnDelete();
            $table->foreignId('blood_glucose_reading_id')->nullable()->constrained('blood_glucose_readings')->restrictOnDelete();
            $table->json('previous_values');
            $table->json('corrected_values');
            $table->foreignId('corrected_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('corrected_at');
            $table->string('reason', 500)->nullable();
            $table->index(['reading_type', 'reading_id', 'corrected_at'], 'health_correction_reading_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_reading_corrections');
        Schema::dropIfExists('blood_glucose_readings');
        Schema::dropIfExists('blood_pressure_readings');
    }
};
