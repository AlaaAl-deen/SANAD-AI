<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();

            $table->string('event_type', 100);
            $table->string('category', 32);
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('subject_type', 191)->nullable();
            $table->string('subject_id', 191)->nullable();
            $table->char('attempted_identity_hmac', 64)->nullable();
            $table->char('correlation_id', 36);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('retain_until')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_type', 'occurred_at'], 'audit_logs_event_type_occurred_at_index');
            $table->index(['category', 'occurred_at'], 'audit_logs_category_occurred_at_index');
            $table->index(['actor_type', 'actor_id', 'occurred_at'], 'audit_logs_actor_index');
            $table->index(['subject_type', 'subject_id', 'occurred_at'], 'audit_logs_subject_index');
            $table->index('attempted_identity_hmac', 'audit_logs_attempted_identity_hmac_index');
            $table->index('correlation_id', 'audit_logs_correlation_id_index');
            $table->index('retain_until', 'audit_logs_retain_until_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
