<?php

namespace App\Modules\Notifications\Application;

use App\Modules\Notifications\Contracts\NotificationRecipientRecoveryContract;
use App\Modules\Notifications\Data\NotificationRecipientRecoveryResult;
use App\Modules\Notifications\Domain\InAppNotificationType;
use App\Modules\Notifications\Domain\NotificationRecipientRecoveryStatus;
use Illuminate\Support\Facades\DB;

final class DatabaseNotificationRecipientRecovery implements NotificationRecipientRecoveryContract
{
    public function recoverUnambiguousRecipient(string $eventKey, InAppNotificationType $expectedType): NotificationRecipientRecoveryResult
    {
        $rows = DB::table('in_app_notifications')->where('event_key', $eventKey)
            ->limit(2)->get(['recipient_account_id', 'type']);

        if ($rows->isEmpty()) {
            return new NotificationRecipientRecoveryResult(NotificationRecipientRecoveryStatus::NotFound);
        }
        if ($rows->count() !== 1) {
            return new NotificationRecipientRecoveryResult(NotificationRecipientRecoveryStatus::Ambiguous);
        }

        $row = $rows->first();
        if ($row->type !== $expectedType->value) {
            return new NotificationRecipientRecoveryResult(NotificationRecipientRecoveryStatus::TypeMismatch);
        }

        $recipientId = (int) $row->recipient_account_id;
        if ($recipientId < 1) {
            return new NotificationRecipientRecoveryResult(NotificationRecipientRecoveryStatus::Ambiguous);
        }

        return new NotificationRecipientRecoveryResult(NotificationRecipientRecoveryStatus::Matched, $recipientId);
    }
}
