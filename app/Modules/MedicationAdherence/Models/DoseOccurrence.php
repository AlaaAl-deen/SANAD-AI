<?php

namespace App\Modules\MedicationAdherence\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class DoseOccurrence extends Model
{
    protected $guarded = ['id', 'medication_id', 'medication_schedule_id', 'patient_profile_id', 'status'];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'immutable_datetime',
            'actual_intake_at' => 'immutable_datetime',
            'taken_recorded_at' => 'immutable_datetime',
            'skipped_at' => 'immutable_datetime',
            'missed_at' => 'immutable_datetime',
            'dosage_value_snapshot' => 'decimal:4',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(DoseAdherenceEvent::class)->orderBy('id');
    }
}
