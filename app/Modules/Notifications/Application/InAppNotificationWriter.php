<?php

namespace App\Modules\Notifications\Application;

use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\Notifications\Contracts\InAppNotificationDispatcher;
use App\Modules\Notifications\Domain\InAppNotificationType;
use Illuminate\Support\Facades\DB;

final class InAppNotificationWriter implements InAppNotificationDispatcher
{
    public function __construct(private readonly AccountDirectoryContract $accounts) {}

    public function dispatch(int $recipientAccountId, InAppNotificationType $type, string $eventKey): bool
    {
        if ($recipientAccountId < 1 || $eventKey === '' || strlen($eventKey) > 160
            || ! $this->accounts->isActiveAccountId($recipientAccountId)) {
            return false;
        }

        $inserted = DB::table('in_app_notifications')->insertOrIgnore([
            'recipient_account_id' => $recipientAccountId,
            'type' => $type->value,
            'event_key' => $eventKey,
            'payload' => '{}',
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $inserted === 1 || DB::table('in_app_notifications')
            ->where('recipient_account_id', $recipientAccountId)
            ->where('type', $type->value)
            ->where('event_key', $eventKey)
            ->exists();
    }

    /** Backwards-compatible application API for existing Notifications listeners. */
    public function write(int $recipientAccountId, InAppNotificationType $type, string $eventKey): void
    {
        $this->dispatch($recipientAccountId, $type, $eventKey);
    }
}
