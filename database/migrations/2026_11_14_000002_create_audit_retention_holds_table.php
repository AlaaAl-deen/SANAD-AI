<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_retention_holds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('audit_log_id');
            $table->text('reason');
            $table->unsignedBigInteger('placed_by_user_id')->nullable();
            $table->timestamp('placed_at')->useCurrent();
            $table->unsignedBigInteger('released_by_user_id')->nullable();
            $table->timestamp('released_at')->nullable();

            $table->unique('audit_log_id', 'audit_retention_holds_audit_log_id_unique');
            $table->index('released_at', 'audit_retention_holds_released_at_index');

            $table->foreign('audit_log_id', 'audit_retention_holds_audit_log_id_foreign')
                ->references('id')
                ->on('audit_logs')
                ->onDelete('restrict');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_retention_holds');
    }
};
