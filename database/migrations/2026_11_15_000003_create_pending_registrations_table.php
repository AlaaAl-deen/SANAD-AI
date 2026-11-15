<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pending_registrations', function (Blueprint $table): void {
            $table->id();
            $table->string('email')->unique();
            $table->char('token_hash', 64)->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('registration_expires_at');
            $table->unsignedTinyInteger('resend_count')->default(0);
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->index('registration_expires_at');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('pending_registrations') && DB::table('pending_registrations')->exists()) {
            throw new RuntimeException('Cannot remove pending registrations while registration state exists.');
        }

        Schema::dropIfExists('pending_registrations');
    }
};
