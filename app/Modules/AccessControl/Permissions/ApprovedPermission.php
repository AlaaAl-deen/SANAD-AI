<?php

namespace App\Modules\AccessControl\Permissions;

final class ApprovedPermission
{
    public const PERSONAL_PROFILES_VIEW_ANY = 'usermanagement.personal_profiles.view_any';

    public const PATIENT_PROFILES_VIEW_ANY = 'usermanagement.patient_profiles.view_any';

    public const CAREGIVER_PROFILES_VIEW_ANY = 'usermanagement.caregiver_profiles.view_any';

    public const PROFILE_PHONE_NUMBERS_DELETE = 'usermanagement.profile_phone_numbers.delete';

    public const AUDIT_HISTORY_VIEW = 'audit.history.view';

    public const ALL = [
        self::PERSONAL_PROFILES_VIEW_ANY,
        self::PATIENT_PROFILES_VIEW_ANY,
        self::CAREGIVER_PROFILES_VIEW_ANY,
        self::PROFILE_PHONE_NUMBERS_DELETE,
        self::AUDIT_HISTORY_VIEW,
    ];

    public static function contains(string $permissionIdentifier): bool
    {
        return in_array($permissionIdentifier, self::ALL, true);
    }
}
