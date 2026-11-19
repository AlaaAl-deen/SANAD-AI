<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('in_app_notifications', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->unsignedBigInteger('recipient_account_id');
            $table->string('type', 80);
            $table->string('event_key', 160);
            $table->json('payload');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->unique(['recipient_account_id', 'event_key'], 'in_app_notifications_recipient_event_unique');
            $table->index(['recipient_account_id', 'read_at', 'created_at'], 'in_app_notifications_recipient_read_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('in_app_notifications');
    }
};
