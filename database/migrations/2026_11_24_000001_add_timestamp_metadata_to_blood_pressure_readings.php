<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blood_pressure_readings', function (Blueprint $table): void {
            $table->string('measured_at_timezone', 64)->nullable();
            $table->enum('timestamp_status', ['resolved', 'unresolved'])
                ->default('unresolved');
        });
    }

    public function down(): void
    {
        foreach (['blood_pressure_readings', 'blood_glucose_readings'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'timestamp_status')
                && DB::table($tableName)->where('timestamp_status', 'resolved')->exists()) {
                throw new RuntimeException(
                    'Cannot roll back timestamp metadata while resolved health readings exist; create a forward-compatible corrective migration.',
                );
            }
        }

        $columns = array_values(array_filter(
            ['measured_at_timezone', 'timestamp_status'],
            static fn (string $column): bool => Schema::hasColumn('blood_pressure_readings', $column),
        ));

        if ($columns !== []) {
            Schema::table('blood_pressure_readings', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
