<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_update_receipts', function (Blueprint $table): void {
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->string('error_category', 64)->nullable();
            $table->timestamp('response_sent_at')->nullable();
            $table->timestamp('callback_acknowledged_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        DB::table('telegram_update_receipts')->whereNotNull('processed_at')->update(['status' => 'processed']);
    }

    public function down(): void
    {
        Schema::table('telegram_update_receipts', function (Blueprint $table): void {
            $table->dropColumn([
                'status', 'attempt_count', 'claimed_at', 'error_category',
                'response_sent_at', 'callback_acknowledged_at', 'updated_at',
            ]);
        });
    }
};
