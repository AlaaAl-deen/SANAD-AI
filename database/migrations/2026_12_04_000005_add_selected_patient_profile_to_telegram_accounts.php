<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('telegram_accounts', function (Blueprint $table): void {
            $table->foreignId('selected_patient_profile_id')->nullable()->after('telegram_id')
                ->constrained('patient_profiles')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_accounts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('selected_patient_profile_id');
        });
    }
};
