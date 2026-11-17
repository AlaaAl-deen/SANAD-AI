<?php

namespace App\Modules\Audit\Data;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class AuditHistoryQuery
{
    public function __construct(
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?string $eventType = null,
        public ?string $resourceType = null,
        public ?string $resourceId = null,
        public int $page = 1,
        public int $perPage = 25,
    ) {
        if ($page < 1 || $page > 1_000_000 || $perPage < 1 || $perPage > 100) {
            throw new InvalidArgumentException('Audit history pagination is outside the permitted range.');
        }

        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidArgumentException('The audit history start time must not follow its end time.');
        }

        if ($eventType !== null && (! preg_match('/^[a-z][a-z0-9]*(\.[a-z0-9_]+){1,5}$/', $eventType) || strlen($eventType) > 100)) {
            throw new InvalidArgumentException('The audit event filter is invalid.');
        }

        if (($resourceType === null) !== ($resourceId === null)) {
            throw new InvalidArgumentException('Audit resource type and ID filters must be supplied together.');
        }

        if ($resourceType !== null && (! in_array($resourceType, ['personal_profile', 'patient_profile', 'caregiver_profile', 'profile_phone_number'], true)
            || trim($resourceId ?? '') === '' || strlen((string) $resourceId) > 191)) {
            throw new InvalidArgumentException('The audit resource filter is invalid.');
        }
    }
}
