<?php

namespace App\Modules\MedicationAdherence\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class DoseOccurrenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'medication' => [
                'name' => $this->medication_name_snapshot,
                'strength' => $this->medication_strength_snapshot,
                'dose_amount' => $this->dosage_value_snapshot,
                'dose_unit' => $this->dosage_unit_snapshot,
                'route' => $this->route_snapshot,
            ],
            'scheduled_at' => $this->scheduled_at?->setTimezone('UTC')->toIso8601String(),
            'timezone' => $this->timezone,
            'grace_period_minutes' => $this->grace_period_minutes,
            'status' => $this->status,
            'actual_intake_at' => $this->actual_intake_at?->setTimezone('UTC')->toIso8601String(),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(static fn ($event): array => [
                'event_type' => $event->event_type,
                'actor_type' => $event->actor_type,
                'recorded_at' => $event->recorded_at?->setTimezone('UTC')->toIso8601String(),
                'actual_intake_at' => $event->actual_intake_at?->setTimezone('UTC')->toIso8601String(),
                'reason' => $event->reason,
            ])),
        ];
    }
}
