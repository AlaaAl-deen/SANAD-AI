<?php

namespace App\Modules\HealthData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BloodPressureReading extends Model
{
    protected $guarded = ['id', 'patient_id', 'recorded_by', 'unit', 'measured_at_timezone', 'timestamp_status'];

    protected function casts(): array
    {
        return ['measured_at' => 'immutable_datetime'];
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(HealthReadingCorrection::class, 'blood_pressure_reading_id');
    }
}
