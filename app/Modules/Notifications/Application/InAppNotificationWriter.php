<?php

namespace App\Modules\Notifications\Application;

use App\Modules\Identity\Contracts\AccountDirectoryContract;
use App\Modules\Notifications\Domain\InAppNotificationType;
use Illuminate\Support\Facades\DB;

final class InAppNotificationWriter
{
    public function __construct(private readonly AccountDirectoryContract $accounts) {}

    public function write(int $recipientAccountId, InAppNotificationType $type, string $eventKey): void
    {
        if ($recipientAccountId < 1 || $eventKey === '' || strlen($eventKey) > 160
            || ! $this->accounts->isActiveAccountId($recipientAccountId)) {
            return;
        }

        DB::table('in_app_notifications')->insertOrIgnore([
            'recipient_account_id' => $recipientAccountId,
            'type' => $type->value,
            'event_key' => $eventKey,
            'payload' => '{}',
            'read_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
