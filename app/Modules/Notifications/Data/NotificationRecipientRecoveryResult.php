<?php

namespace App\Modules\Notifications\Data;

use App\Modules\Notifications\Domain\NotificationRecipientRecoveryStatus;

final readonly class NotificationRecipientRecoveryResult
{
    public function __construct(
        public NotificationRecipientRecoveryStatus $status,
        public ?int $recipientAccountId = null,
    ) {}
}
