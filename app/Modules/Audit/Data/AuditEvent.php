<?php

namespace App\Modules\Audit\Data;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Audit-owned data-transfer object.
 *
 * This is not a domain event and is never dispatched. Validation happens
 * before persistence so that the recorder only receives valid values.
 */
final class AuditEvent
{
    public const ACTOR_USER = 'user';

    public const ACTOR_SYSTEM = 'system';

    public const ACTOR_GUEST = 'guest';

    public readonly string $eventType;

    public readonly AuditCategory $category;

    public readonly string $actorType;

    public readonly ?int $actorId;

    public readonly ?string $subjectType;

    public readonly ?string $subjectId;

    public readonly DateTimeImmutable $occurredAt;

    public readonly ?string $ipAddress;

    public readonly ?string $userAgent;

    public readonly array $metadata;

    public readonly ?string $correlationId;

    public readonly ?string $attemptedIdentityHmac;

    public function __construct(
        string $eventType,
        AuditCategory $category,
        string $actorType,
        ?int $actorId,
        ?string $subjectType,
        string|int|null $subjectId,
        DateTimeImmutable $occurredAt,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        array $metadata = [],
        ?string $correlationId = null,
        ?string $attemptedIdentityHmac = null,
    ) {
        if (! preg_match('/^[a-z][a-z0-9]*(\.[a-z0-9_]+){1,5}$/', $eventType) || strlen($eventType) > 100) {
            throw new InvalidArgumentException('The audit event type is not valid.');
        }

        if (! in_array($actorType, [self::ACTOR_USER, self::ACTOR_SYSTEM, self::ACTOR_GUEST], true)) {
            throw new InvalidArgumentException('The audit actor type is not valid.');
        }

        if ($actorType === self::ACTOR_USER) {
            if ($actorId === null || $actorId < 1) {
                throw new InvalidArgumentException('A user actor requires a positive actor ID.');
            }
        } elseif ($actorId !== null) {
            throw new InvalidArgumentException('Only a user actor may carry an actor ID.');
        }

        if (($subjectType === null) !== ($subjectId === null)) {
            throw new InvalidArgumentException('Subject type and subject ID must both be set or both be null.');
        }

        if ($subjectType !== null) {
            if (trim($subjectType) === '' || mb_strlen($subjectType) > 191) {
                throw new InvalidArgumentException('The audit subject type is not valid.');
            }

            if (mb_strlen((string) $subjectId) > 191) {
                throw new InvalidArgumentException('The audit subject ID is not valid.');
            }
        }

        if ($ipAddress !== null && filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('The audit IP address is not valid.');
        }

        if ($correlationId !== null && ! Str::isUuid($correlationId)) {
            throw new InvalidArgumentException('The audit correlation ID is not valid.');
        }

        if ($attemptedIdentityHmac !== null && ! preg_match('/^[0-9a-f]{64}$/', $attemptedIdentityHmac)) {
            throw new InvalidArgumentException('The attempted-identity HMAC is not valid.');
        }

        $this->eventType = $eventType;
        $this->category = $category;
        $this->actorType = $actorType;
        $this->actorId = $actorId;
        $this->subjectType = $subjectType;
        $this->subjectId = $subjectId === null ? null : (string) $subjectId;
        $this->occurredAt = $occurredAt->setTimezone(new DateTimeZone('UTC'));
        $this->ipAddress = $ipAddress;
        $this->userAgent = $userAgent === null ? null : mb_substr($userAgent, 0, 512);
        $this->metadata = $metadata;
        $this->correlationId = $correlationId;
        $this->attemptedIdentityHmac = $attemptedIdentityHmac;
    }
}
