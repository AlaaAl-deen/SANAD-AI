<?php

namespace App\Modules\HealthData\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\HealthData\Models\HealthReadingCorrection;
use DateTimeImmutable;
use InvalidArgumentException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class HealthReadingManager
{
    private readonly MeasurementTimestampResolver $timestampResolver;

    public function __construct(
        private readonly PatientDataAccessContract $access,
        private readonly AuditRecorder $audit,
        ?MeasurementTimestampResolver $timestampResolver = null,
    ) {
        $this->timestampResolver = $timestampResolver ?? new MeasurementTimestampResolver;
    }

    public function authorize(Authenticatable $actor, int $patientId, bool $record = false): void
    {
        if (! $this->canAccess($actor, $patientId, $record)) {
            throw new AuthorizationException('You are not authorized to access this patient data.');
        }
    }

    public function canAccess(Authenticatable $actor, int $patientId, bool $record = false): bool
    {
        try {
            return $this->access->allowsPatientSelfAccess($actor, $patientId)
                || $this->access->allowsCaregiverPermission(
                    $actor, $patientId, $record ? PermissionGroup::HealthDataRecord : PermissionGroup::HealthDataView,
                );
        } catch (Throwable) {
            return false;
        }
    }

    public function recordPressure(Authenticatable $actor, int $patientId, array $data): BloodPressureReading
    {
        $this->authorize($actor, $patientId, true);
        $timestamp = $this->timestampResolver->resolve(
            $data['measured_at'] ?? null,
            $data['measured_at_timezone'] ?? null,
        );
        unset($data['measured_at'], $data['measured_at_timezone'], $data['timestamp_status']);
        $reading = new BloodPressureReading;
        $reading->fill($data);
        $reading->forceFill([
            ...$timestamp,
            'timestamp_status' => 'resolved',
            'patient_id' => $patientId,
            'recorded_by' => (int) $actor->getAuthIdentifier(),
            'unit' => 'mmHg',
        ])->save();
        $this->audit('healthdata.blood_pressure.recorded', $actor, $patientId, $reading->id);

        return $reading;
    }

    public function recordGlucose(Authenticatable $actor, int $patientId, array $data): BloodGlucoseReading
    {
        $this->authorize($actor, $patientId, true);
        $timestamp = $this->timestampResolver->resolve(
            $data['measured_at'] ?? null,
            $data['measured_at_timezone'] ?? null,
        );
        unset($data['measured_at'], $data['measured_at_timezone'], $data['timestamp_status']);
        $reading = new BloodGlucoseReading;
        $reading->fill($data);
        $reading->forceFill([
            ...$timestamp,
            'timestamp_status' => 'resolved',
            'patient_id' => $patientId,
            'recorded_by' => (int) $actor->getAuthIdentifier(),
            'context' => $data['context'] ?? 'unspecified',
        ])->save();
        $this->audit('healthdata.blood_glucose.recorded', $actor, $patientId, $reading->id);

        return $reading;
    }

    public function correct(Authenticatable $actor, string $type, int $id, array $data): Model
    {
        $timestampRequested = array_key_exists('measured_at', $data);
        $timezoneProvided = array_key_exists('measured_at_timezone', $data);
        if (array_key_exists('timestamp_status', $data)) {
            throw ValidationException::withMessages([
                'timestamp_status' => 'Timestamp status is assigned by the system.',
            ]);
        }
        if ($timestampRequested !== $timezoneProvided) {
            throw ValidationException::withMessages([
                ($timestampRequested ? 'measured_at_timezone' : 'measured_at') => 'Provide both timestamp and measurement timezone.',
            ]);
        }

        $class = $type === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $record = $class::query()->findOrFail($id);
        $this->authorize($actor, (int) $record->patient_id, true);
        $updated = DB::transaction(function () use ($class, $id, $actor, $type, $data, $timestampRequested): Model {
            $record = $class::query()->lockForUpdate()->findOrFail($id);
            $fields = $type === 'blood_pressure'
                ? ['systolic', 'diastolic', 'pulse', 'measured_at', 'notes']
                : ['value', 'unit', 'context', 'measured_at', 'notes'];
            $previous = array_intersect_key($record->getAttributes(), array_flip($fields));
            $changes = array_intersect_key($data, array_flip($fields));
            unset($changes['measured_at']);

            $resolvedTimestamp = null;
            $previousTimestampMetadata = null;
            if ($timestampRequested) {
                if ($record->timestamp_status !== 'resolved') {
                    throw ValidationException::withMessages([
                        'measured_at' => 'Unresolved historical timestamps cannot be edited.',
                    ]);
                }

                $previousTimestampMetadata = [
                    'measured_at' => $record->getRawOriginal('measured_at'),
                    'measured_at_timezone' => $record->getRawOriginal('measured_at_timezone'),
                    'timestamp_status' => $record->getRawOriginal('timestamp_status'),
                ];
                $previous = array_replace($previous, $previousTimestampMetadata);

                try {
                    $resolvedTimestamp = $this->timestampResolver->resolve(
                        $data['measured_at'],
                        $data['measured_at_timezone'],
                    );
                } catch (InvalidArgumentException) {
                    throw ValidationException::withMessages([
                        'measured_at' => 'Enter a valid measurement timestamp and timezone.',
                        'measured_at_timezone' => 'Choose a valid measurement timezone for this timestamp.',
                    ]);
                }
            }

            if ($changes === []) {
                if (! $timestampRequested) {
                    throw ValidationException::withMessages(['reading' => 'Provide at least one field to correct.']);
                }
            }

            $record->fill($changes);
            if ($resolvedTimestamp !== null) {
                $record->forceFill($resolvedTimestamp + ['timestamp_status' => 'resolved']);
            }
            $record->save();
            $record->refresh();

            $corrected = array_intersect_key($record->getAttributes(), array_flip($fields));
            if ($resolvedTimestamp !== null) {
                $corrected = array_replace($corrected, [
                    'measured_at' => $record->getRawOriginal('measured_at'),
                    'measured_at_timezone' => $record->getRawOriginal('measured_at_timezone'),
                    'timestamp_status' => $record->getRawOriginal('timestamp_status'),
                ]);
            }

            HealthReadingCorrection::query()->create([
                'reading_type' => $type, 'reading_id' => $record->id,
                'blood_pressure_reading_id' => $type === 'blood_pressure' ? $record->id : null,
                'blood_glucose_reading_id' => $type === 'blood_glucose' ? $record->id : null,
                'previous_values' => $previous, 'corrected_values' => $corrected,
                'corrected_by' => (int) $actor->getAuthIdentifier(), 'corrected_at' => now(),
                'reason' => $data['reason'] ?? null,
            ]);

            return $record;
        });
        $this->audit("healthdata.{$type}.corrected", $actor, (int) $updated->patient_id, (int) $updated->getKey());

        return $updated;
    }

    private function audit(string $event, Authenticatable $actor, int $patientId, int $readingId): void
    {
        try {
            $this->audit->record(new AuditEvent(
                $event, AuditCategory::Medical, AuditEvent::ACTOR_USER, (int) $actor->getAuthIdentifier(),
                'health_reading', $readingId, new DateTimeImmutable,
                metadata: ['profile_id' => $patientId],
            ));
        } catch (Throwable $e) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->warning('healthdata.audit.failed', ['event_type' => $event, 'actor_id' => $actor->getAuthIdentifier(), 'record_id' => $readingId, 'exception_class' => $e::class]);
            } catch (Throwable) {
            }
        }
    }
}
