<?php

namespace App\Modules\CareNetwork\Domain;

enum PermissionGroup: string
{
    case HealthDataView = 'health_data.view';
    case HealthDataRecord = 'health_data.record';
    case MedicationsManage = 'medications.manage';
    case MedicationAdherenceManage = 'medication_adherence.manage';

    /**
     * WP03-BR-012 grants only view and record after a caregiver request is accepted.
     * WP-02 continues to persist the groups selected by its patient or representative.
     *
     * @return list<string>
     */
    public static function caregiverRequestBasicSet(): array
    {
        return [self::HealthDataView->value, self::HealthDataRecord->value];
    }

    /** @return list<string> */
    public static function primaryCaregiverSet(): array
    {
        return self::values();
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $group): string => $group->value, self::cases());
    }
}
