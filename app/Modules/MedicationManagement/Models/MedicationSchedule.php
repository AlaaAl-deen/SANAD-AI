<?php

namespace App\Modules\MedicationManagement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MedicationSchedule extends Model
{
    protected $guarded = ['id', 'patient_medication_id'];

    protected function casts(): array
    {
        return [
            'scheduled_times' => 'array',
            'scheduled_days' => 'array',
            'effective_start_date' => 'immutable_date',
            'effective_end_date' => 'immutable_date',
        ];
    }

    public function medication(): BelongsTo
    {
        return $this->belongsTo(PatientMedication::class, 'patient_medication_id');
    }
}
