<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_update_receipts', function (Blueprint $table): void {
            $table->string('claim_token', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_update_receipts', function (Blueprint $table): void {
            $table->dropColumn('claim_token');
        });
    }
};
