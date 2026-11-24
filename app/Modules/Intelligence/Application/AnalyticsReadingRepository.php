<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Model;

/** Retrieves bounded, timestamp-resolved reading sets for one authorized patient profile. */
class AnalyticsReadingRepository
{
    public const MAX_READINGS_PER_SET = 10_000;

    /** @return list<Model> */
    public function bloodPressure(int $patientProfileId, DateTimeImmutable $startUtc, DateTimeImmutable $endUtc): array
    {
        return $this->readings(BloodPressureReading::class, $patientProfileId, $startUtc, $endUtc);
    }

    /** @return list<Model> */
    public function bloodGlucose(int $patientProfileId, DateTimeImmutable $startUtc, DateTimeImmutable $endUtc): array
    {
        return $this->readings(BloodGlucoseReading::class, $patientProfileId, $startUtc, $endUtc);
    }

    /** @return list<Model> */
    private function readings(
        string $modelClass,
        int $patientProfileId,
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
    ): array {
        $utc = new DateTimeZone('UTC');
        $firstUtcDate = $startUtc->setTimezone($utc)->format('Y-m-d');
        $lastInstant = $endUtc->modify('-1 microsecond');
        $lastUtcDate = $lastInstant->setTimezone($utc)->format('Y-m-d');
        $exclusiveDate = (new DateTimeImmutable($lastUtcDate.' 00:00:00', $utc))
            ->modify('+1 day')->format('Y-m-d');

        $columns = $modelClass === BloodPressureReading::class
            ? ['systolic', 'diastolic', 'pulse', 'unit', 'measured_at', 'timestamp_status']
            : ['value', 'unit', 'context', 'measured_at', 'timestamp_status'];

        return $modelClass::query()
            ->select($columns)
            ->where('patient_id', $patientProfileId)
            ->where('timestamp_status', 'resolved')
            ->where('measured_at', '>=', $firstUtcDate.' 00:00:00')
            ->where('measured_at', '<', $exclusiveDate.' 00:00:00')
            ->orderBy('measured_at')
            ->orderBy('id')
            ->limit(self::MAX_READINGS_PER_SET + 1)
            ->get()
            ->all();
    }
}
