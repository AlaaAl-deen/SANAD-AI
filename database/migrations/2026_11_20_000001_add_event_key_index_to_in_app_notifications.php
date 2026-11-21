<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('in_app_notifications', function (Blueprint $table): void {
            $table->index('event_key', 'in_app_notifications_event_key_index');
        });
    }

    public function down(): void
    {
        Schema::table('in_app_notifications', function (Blueprint $table): void {
            $table->dropIndex('in_app_notifications_event_key_index');
        });
    }
};
