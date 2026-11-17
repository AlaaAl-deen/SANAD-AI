<?php

namespace App\Modules\Identity\Events;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use InvalidArgumentException;

class UserRegistrationCompleted implements ShouldDispatchAfterCommit
{
    public readonly int $user_id;

    public readonly DateTimeImmutable $occurred_at;

    public function __construct(int $user_id, DateTimeImmutable $occurred_at)
    {
        if ($user_id < 1) {
            throw new InvalidArgumentException('The registration event requires a positive user ID.');
        }

        $this->user_id = $user_id;
        $this->occurred_at = $occurred_at->setTimezone(new DateTimeZone('UTC'));
    }
}
