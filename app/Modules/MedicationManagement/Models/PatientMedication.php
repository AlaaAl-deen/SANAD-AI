<?php

namespace App\Modules\MedicationManagement\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class PatientMedication extends Model
{
    protected $guarded = ['id', 'patient_id', 'created_by', 'status'];

    protected function casts(): array
    {
        return ['dosage_value' => 'decimal:4', 'start_date' => 'immutable_date', 'end_date' => 'immutable_date'];
    }

    public function schedule(): HasOne
    {
        return $this->hasOne(MedicationSchedule::class, 'patient_medication_id');
    }

    public function changes(): HasMany
    {
        return $this->hasMany(MedicationChangeHistory::class, 'patient_medication_id')->orderByDesc('created_at')->orderByDesc('id');
    }
}
