<?php

namespace App\Modules\Notifications\Contracts;

use App\Modules\Notifications\Domain\InAppNotificationType;

/** Published boundary for idempotent in-app notification delivery. */
interface InAppNotificationDispatcher
{
    /** True when this key exists for the recipient and type; false for inactive recipients or invalid input. */
    public function dispatch(int $recipientAccountId, InAppNotificationType $type, string $eventKey): bool;
}
