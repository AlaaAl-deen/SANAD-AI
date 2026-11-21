<?php

namespace App\Modules\MedicationManagement\Data;

final readonly class MedicationScheduleSnapshot
{
    /**
     * @param  list<string>  $scheduledTimes  Local clock times in HH:mm form.
     * @param  list<string>  $scheduledDays  Weekday codes or an empty list.
     */
    public function __construct(
        public int $medicationId,
        public int $patientProfileId,
        public string $medicationName,
        public ?string $strength,
        public string $dosageValue,
        public string $dosageUnit,
        public string $route,
        public string $frequencyType,
        public ?int $frequencyInterval,
        public array $scheduledTimes,
        public array $scheduledDays,
        public string $timezone,
        public string $effectiveStartDate,
        public ?string $effectiveEndDate,
        public int $scheduleId = 0,
        public string $medicationStatus = 'ACTIVE',
        public ?string $medicationStartDate = null,
        public ?string $medicationEndDate = null,
    ) {}
}
