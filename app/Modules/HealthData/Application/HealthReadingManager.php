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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

final class HealthReadingManager
{
    public function __construct(private readonly PatientDataAccessContract $access, private readonly AuditRecorder $audit) {}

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
        $reading = new BloodPressureReading;
        $reading->fill($data);
        $reading->forceFill(['patient_id' => $patientId, 'recorded_by' => (int) $actor->getAuthIdentifier(), 'unit' => 'mmHg'])->save();
        $this->audit('healthdata.blood_pressure.recorded', $actor, $patientId, $reading->id);

        return $reading;
    }

    public function recordGlucose(Authenticatable $actor, int $patientId, array $data): BloodGlucoseReading
    {
        $this->authorize($actor, $patientId, true);
        $reading = new BloodGlucoseReading;
        $reading->fill($data);
        $reading->forceFill(['patient_id' => $patientId, 'recorded_by' => (int) $actor->getAuthIdentifier(), 'context' => $data['context'] ?? 'unspecified'])->save();
        $this->audit('healthdata.blood_glucose.recorded', $actor, $patientId, $reading->id);

        return $reading;
    }

    public function correct(Authenticatable $actor, string $type, int $id, array $data): Model
    {
        $class = $type === 'blood_pressure' ? BloodPressureReading::class : BloodGlucoseReading::class;
        $record = $class::query()->findOrFail($id);
        $this->authorize($actor, (int) $record->patient_id, true);
        $updated = DB::transaction(function () use ($class, $id, $actor, $type, $data): Model {
            $record = $class::query()->lockForUpdate()->findOrFail($id);
            $fields = $type === 'blood_pressure'
                ? ['systolic', 'diastolic', 'pulse', 'measured_at', 'notes']
                : ['value', 'unit', 'context', 'measured_at', 'notes'];
            $previous = array_intersect_key($record->getAttributes(), array_flip($fields));
            $changes = array_intersect_key($data, array_flip($fields));
            if ($changes === []) {
                throw ValidationException::withMessages(['reading' => 'Provide at least one field to correct.']);
            }
            $next = array_replace($previous, $changes);
            HealthReadingCorrection::query()->create([
                'reading_type' => $type, 'reading_id' => $record->id,
                'blood_pressure_reading_id' => $type === 'blood_pressure' ? $record->id : null,
                'blood_glucose_reading_id' => $type === 'blood_glucose' ? $record->id : null,
                'previous_values' => $previous, 'corrected_values' => $next,
                'corrected_by' => (int) $actor->getAuthIdentifier(), 'corrected_at' => now(),
                'reason' => $data['reason'] ?? null,
            ]);
            $record->fill($changes)->save();

            return $record->refresh();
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
