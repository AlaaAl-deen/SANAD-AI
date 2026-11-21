<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dose_reminders', function (Blueprint $table): void {
            $table->unsignedBigInteger('recipient_account_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dose_reminders', function (Blueprint $table): void {
            $table->dropColumn('recipient_account_id');
        });
    }
};
