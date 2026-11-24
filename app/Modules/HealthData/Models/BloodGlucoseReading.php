<?php

namespace App\Modules\HealthData\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class BloodGlucoseReading extends Model
{
    protected $guarded = ['id', 'patient_id', 'recorded_by', 'measured_at_timezone', 'timestamp_status'];

    protected function casts(): array
    {
        return ['value' => 'decimal:3', 'measured_at' => 'immutable_datetime'];
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(HealthReadingCorrection::class, 'blood_glucose_reading_id');
    }
}
