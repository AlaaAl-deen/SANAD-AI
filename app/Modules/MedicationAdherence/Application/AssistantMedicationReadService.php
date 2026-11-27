<?php

namespace App\Modules\MedicationAdherence\Application;

use App\Modules\CareNetwork\Contracts\PatientDataAccessContract;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Read-only, bounded assistant projection for authorized adherence records. */
final class AssistantMedicationReadService
{
    public const MAX_RESULTS = 10;

    public function __construct(private readonly PatientDataAccessContract $access) {}

    /** @return array{records: Collection, total_count: int, truncated: bool} */
    public function occurrences(Authenticatable $actor, int $patientId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc): array
    {
        $this->authorize($actor, $patientId);
        $query = $this->occurrenceWindow($patientId, $startUtc, $endUtc);
        $count = (clone $query)->count();
        $rows = $query->orderByDesc('scheduled_at')->orderByDesc('id')->limit(self::MAX_RESULTS)->get();
        return ['records' => $rows, 'total_count' => $count, 'truncated' => $count > $rows->count()];
    }

    /** Read already-generated occurrences from now through seven local calendar days. */
    public function upcomingOccurrences(Authenticatable $actor, int $patientId): array
    {
        $this->authorize($actor, $patientId);
        $zone = new \DateTimeZone('Asia/Aden');
        $now = CarbonImmutable::now($zone);
        // Persisted occurrence timestamps have second precision. Round an
        // in-between current instant up so a row from the current second is
        // never presented as upcoming after its actual instant has passed.
        if ($now->micro !== 0) {
            $now = $now->setMicrosecond(0)->addSecond();
        }
        $end = $now->startOfDay()->addDays(7)->setTimezone('UTC');
        $query = $this->occurrenceWindow($patientId, $now->setTimezone('UTC'), $end);
        $count = (clone $query)->count();
        $rows = $query->orderBy('scheduled_at')->orderBy('id')->limit(self::MAX_RESULTS)->get();
        return ['records' => $rows, 'total_count' => $count, 'truncated' => $count > $rows->count()];
    }

    /** @return array{records: Collection, total_count: int, truncated: bool} */
    public function reminders(Authenticatable $actor, int $patientId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc): array
    {
        $this->authorize($actor, $patientId);
        $this->assertValidWindow($startUtc, $endUtc);
        $query = DoseReminder::query()->select(['dose_reminders.dose_occurrence_id','dose_reminders.reminder_type','dose_reminders.scheduled_for','dose_reminders.status','dose_reminders.sent_at','dose_occurrences.status as related_occurrence_status'])
            ->join('dose_occurrences', 'dose_occurrences.id', '=', 'dose_reminders.dose_occurrence_id')
            ->where('dose_occurrences.patient_profile_id', $patientId)
            ->whereIn('dose_reminders.reminder_type', ['BEFORE_DOSE','DOSE_DUE','DOSE_MISSED'])
            ->where('dose_reminders.scheduled_for', '>=', $this->utcSecond($startUtc))
            ->where('dose_reminders.scheduled_for', '<', $this->utcSecond($endUtc));
        $count = (clone $query)->count();
        $rows = $query->orderByDesc('dose_reminders.scheduled_for')->orderByDesc('dose_reminders.id')->limit(self::MAX_RESULTS)->get();
        return ['records' => $rows, 'total_count' => $count, 'truncated' => $count > $rows->count()];
    }

    private function occurrenceWindow(int $patientId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc)
    {
        $this->assertValidWindow($startUtc, $endUtc);
        return DoseOccurrence::query()->where('patient_profile_id', $patientId)
            ->where('scheduled_at', '>=', $this->utcSecond($startUtc))
            ->where('scheduled_at', '<', $this->utcSecond($endUtc));
    }

    private function assertValidWindow(\DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc): void
    {
        if ($startUtc >= $endUtc) {
            throw ValidationException::withMessages(['date_range' => 'The start instant must be earlier than the end instant.']);
        }
    }

    private function utcSecond(\DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function authorize(Authenticatable $actor, int $patientId): void
    {
        try {
            $allowed = $this->access->allowsPatientSelfAccess($actor, $patientId)
                || $this->access->allowsCaregiverPermission($actor, $patientId, PermissionGroup::MedicationAdherenceManage);
        } catch (Throwable) { $allowed = false; }
        if (! $allowed) throw new AuthorizationException('You are not authorized to access adherence for this patient.');
    }
}
