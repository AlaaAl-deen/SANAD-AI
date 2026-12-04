<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('telegram_link_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('otp_hash', 64);
            $table->unsignedTinyInteger('attempt_count')->default(0);
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'consumed_at', 'expires_at'], 'telegram_link_user_pending_index');
        });

        Schema::create('telegram_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('telegram_id')->unique();
            $table->timestamp('linked_at');
            $table->timestamps();
            $table->unique('user_id');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_accounts');
        Schema::dropIfExists('telegram_link_operations');
    }
};
