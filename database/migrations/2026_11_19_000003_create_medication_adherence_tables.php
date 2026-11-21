<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dose_occurrences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('medication_id')->constrained('patient_medications')->restrictOnDelete();
            $table->foreignId('medication_schedule_id')->constrained('medication_schedules')->restrictOnDelete();
            $table->foreignId('patient_profile_id')->constrained('patient_profiles')->restrictOnDelete();
            $table->timestamp('scheduled_at');
            $table->string('timezone', 64);
            $table->unsignedSmallInteger('grace_period_minutes');
            $table->string('status', 20)->default('SCHEDULED');
            $table->timestamp('actual_intake_at')->nullable();
            $table->timestamp('taken_recorded_at')->nullable();
            $table->timestamp('skipped_at')->nullable();
            $table->timestamp('missed_at')->nullable();
            $table->timestamps();
            $table->unique(['medication_schedule_id', 'scheduled_at'], 'dose_occurrences_schedule_time_unique');
            $table->index(['patient_profile_id', 'scheduled_at', 'status'], 'dose_occurrences_patient_time_status_index');
            $table->index(['status', 'scheduled_at'], 'dose_occurrences_status_time_index');
        });

        Schema::create('dose_adherence_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dose_occurrence_id')->constrained('dose_occurrences')->restrictOnDelete();
            $table->foreignId('patient_profile_id')->constrained('patient_profiles')->restrictOnDelete();
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('actor_type', 16);
            $table->string('event_type', 24);
            $table->timestamp('recorded_at');
            $table->timestamp('actual_intake_at')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamps();
            $table->index(['dose_occurrence_id', 'id'], 'dose_adherence_events_occurrence_index');
        });

        Schema::create('dose_reminders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dose_occurrence_id')->constrained('dose_occurrences')->restrictOnDelete();
            $table->string('reminder_type', 20);
            $table->timestamp('scheduled_for');
            $table->string('status', 16)->default('PENDING');
            $table->timestamp('sent_at')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 120)->nullable();
            $table->timestamps();
            $table->unique(['dose_occurrence_id', 'reminder_type'], 'dose_reminders_occurrence_type_unique');
            $table->index(['status', 'scheduled_for'], 'dose_reminders_due_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dose_reminders');
        Schema::dropIfExists('dose_adherence_events');
        Schema::dropIfExists('dose_occurrences');
    }
};
