<?php

namespace App\Modules\Notifications\Contracts;

use App\Modules\Notifications\Data\NotificationRecipientRecoveryResult;
use App\Modules\Notifications\Domain\InAppNotificationType;

/** Published read boundary for recovering a reminder recipient from durable notifications. */
interface NotificationRecipientRecoveryContract
{
    public function recoverUnambiguousRecipient(string $eventKey, InAppNotificationType $expectedType): NotificationRecipientRecoveryResult;
}
