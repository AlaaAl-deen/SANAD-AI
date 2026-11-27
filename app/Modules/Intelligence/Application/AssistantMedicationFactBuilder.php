<?php

namespace App\Modules\Intelligence\Application;

use App\Modules\MedicationAdherence\Models\DoseOccurrence;
use App\Modules\MedicationAdherence\Models\DoseReminder;
use App\Modules\MedicationManagement\Data\MedicationScheduleSnapshot;
use DateTimeImmutable;
use DateTimeZone;

/** Projects already-authorized medication records into minimized AI06 facts. */
final class AssistantMedicationFactBuilder
{
    public const MAX_FACTS = 10;

    public function schedules(array $snapshots, string $requestId): array
    {
        $facts = [];
        foreach (array_slice($snapshots, 0, self::MAX_FACTS) as $snapshot) {
            if (! $snapshot instanceof MedicationScheduleSnapshot || $snapshot->medicationStatus !== 'ACTIVE') continue;
            $facts[] = $this->fact($requestId, count($facts), 'medication_schedule', [
                'kind'=>'medication_schedule','medication_name'=>$snapshot->medicationName,'status'=>'ACTIVE',
                'frequency_type'=>$snapshot->frequencyType,'frequency_interval'=>$snapshot->frequencyInterval,
                'scheduled_times'=>array_values($snapshot->scheduledTimes),'scheduled_days'=>array_values($snapshot->scheduledDays),
                'timezone'=>$snapshot->timezone,'medication_start_date'=>$snapshot->medicationStartDate,
                'medication_end_date'=>$snapshot->medicationEndDate,'effective_start_date'=>$snapshot->effectiveStartDate,
                'effective_end_date'=>$snapshot->effectiveEndDate,
            ]);
        }
        return $this->result($facts, count($snapshots));
    }

    public function occurrences(array $result, string $requestId, string $emptyCode = 'no_occurrences_in_period'): array
    {
        return $this->records($result, $requestId, 'dose_occurrence', $emptyCode, function (DoseOccurrence $row): array {
            return ['kind'=>'dose_occurrence','medication_name'=>$row->medication_name_snapshot ?: null,
                'scheduled_at'=>$this->utc($row->getRawOriginal('scheduled_at')),'timezone'=>$row->timezone,'status'=>$row->status,
                'actual_intake_at'=>$this->nullableUtc($row->getRawOriginal('actual_intake_at')),
                'taken_recorded_at'=>$this->nullableUtc($row->getRawOriginal('taken_recorded_at')),
                'skipped_at'=>$this->nullableUtc($row->getRawOriginal('skipped_at')),'missed_at'=>$this->nullableUtc($row->getRawOriginal('missed_at'))];
        });
    }

    public function reminders(array $result, string $requestId): array
    {
        return $this->records($result, $requestId, 'medication_reminder', 'no_reminders_in_period', function (DoseReminder $row): array {
            return ['kind'=>'medication_reminder','reminder_type'=>$row->reminder_type,'reminder_status'=>$row->status,
                'scheduled_for'=>$this->utc($row->getRawOriginal('scheduled_for')),
                'sent_at'=>$this->nullableUtc($row->getRawOriginal('sent_at')),
                'related_occurrence_status'=>$row->related_occurrence_status ?: null];
        });
    }

    private function records(array $result, string $requestId, string $type, string $emptyCode, callable $project): array
    {
        $total = (int) ($result['total_count'] ?? 0); $rows = array_slice($result['records']->all(), 0, self::MAX_FACTS); $facts = [];
        foreach ($rows as $row) $facts[] = $this->fact($requestId, count($facts), $type, $project($row));
        if ($total === 0) $facts[] = $this->fact($requestId, 0, 'finding', ['kind'=>'finding','code'=>$emptyCode]);
        return $this->result($facts, $total);
    }

    private function result(array $facts, int $total): array
    {
        $facts = array_slice($facts, 0, self::MAX_FACTS);
        return ['facts'=>$facts,'total_count'=>$total,'returned_count'=>count($facts),'truncated'=>$total > count($facts)];
    }

    private function fact(string $requestId, int $index, string $type, array $value): array
    {
        return ['fact_id'=>'f_'.substr(hash('sha256',$requestId.':med:'.$index),0,8),'fact_type'=>$type,'value'=>$value];
    }

    private function nullableUtc(?string $value): ?string { return $value === null ? null : $this->utc($value); }
    private function utc(string $value): string { return (new DateTimeImmutable($value,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'); }
}
