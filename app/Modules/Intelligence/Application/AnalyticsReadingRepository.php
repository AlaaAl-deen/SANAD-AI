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

    /** V2 bounded set retrieval; caller rejects the 10,001st row before submission. */
    public function assistantAnalyticsPeriodCount(string $metric, int $patientProfileId, DateTimeImmutable $start, DateTimeImmutable $end): int
    {
        $model = $metric === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        return $model::query()->where('patient_id',$patientProfileId)->where('timestamp_status','resolved')
            ->where('measured_at','>=',$this->assistantSqlBoundary($start))->where('measured_at','<',$this->assistantSqlBoundary($end))->count();
    }

    /** V2 bounded set retrieval; caller rejects the 10,001st row before submission. */
    public function assistantAnalyticsPeriod(string $metric, int $patientProfileId, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $model = $metric === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $columns = $metric === 'blood_pressure'
            ? ['systolic','diastolic','pulse','unit','measured_at','timestamp_status']
            : ['value','unit','context','measured_at','timestamp_status'];
        return $model::query()->select($columns)->where('patient_id',$patientProfileId)
            ->where('timestamp_status','resolved')->where('measured_at','>=',$this->assistantSqlBoundary($start))
            ->where('measured_at','<',$this->assistantSqlBoundary($end))
            ->orderBy('measured_at')->orderBy('id')->limit(self::MAX_READINGS_PER_SET + 1)->get()->all();
    }

    private function assistantSqlBoundary(DateTimeImmutable $instant): string
    {
        return $instant->format('u') === '000000' ? $instant->format('Y-m-d H:i:s') : $instant->format('Y-m-d H:i:s.u');
    }

    /** @return array{readings: list<Model>, total_count: int} */
    public function assistantPeriod(string $metric, int $patientProfileId, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $model = $metric === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $query = $model::query()->where('patient_id', $patientProfileId)->where('timestamp_status', 'resolved')
            // SQLite stores these DATETIME values as text in the test suite. Keep
            // date-only query boundaries at second precision so equality at the
            // start is included and equality at the exclusive end is excluded.
            ->where('measured_at', '>=', $start->format('Y-m-d H:i:s'))->where('measured_at', '<', $end->format('Y-m-d H:i:s'));
        $total = (clone $query)->count();
        $columns = $metric === 'blood_pressure' ? ['systolic','diastolic','pulse','unit','measured_at','timestamp_status'] : ['value','unit','measured_at','timestamp_status'];
        $rows = $query->select($columns)->orderBy('measured_at')->orderBy('id')->limit(10)->get()->all();
        return ['readings' => $rows, 'total_count' => $total];
    }

    public function assistantLatest(string $metric, int $patientProfileId, ?DateTimeImmutable $start, ?DateTimeImmutable $end): ?Model
    {
        $model = $metric === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $columns = $metric === 'blood_pressure' ? ['systolic','diastolic','pulse','unit','measured_at','timestamp_status'] : ['value','unit','measured_at','timestamp_status'];
        $query = $model::query()->select($columns)->where('patient_id', $patientProfileId)->where('timestamp_status', 'resolved');
        if ($start !== null) $query->where('measured_at', '>=', $start->format('Y-m-d H:i:s'));
        if ($end !== null) $query->where('measured_at', '<', $end->format('Y-m-d H:i:s'));
        return $query->orderByDesc('measured_at')->orderByDesc('id')->limit(1)->first();
    }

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
