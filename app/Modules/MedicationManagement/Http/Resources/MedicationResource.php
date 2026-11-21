<?php

namespace App\Modules\MedicationManagement\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MedicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'patient_id' => $this->patient_id,
            'medication_name' => $this->medication_name,
            'strength' => $this->strength,
            'dosage_value' => $this->dosage_value,
            'dosage_unit' => $this->dosage_unit,
            'route' => $this->route,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'prescription_source' => $this->prescription_source,
            'prescription_source_details' => $this->prescription_source_details,
            'instructions' => $this->instructions,
            'status' => $this->status,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            'schedule' => $this->whenLoaded('schedule'),
        ];
    }
}
