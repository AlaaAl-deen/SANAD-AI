<?php

namespace App\Modules\UserManagement\Listeners;

use App\Modules\Identity\Events\UserRegistrationCompleted;
use App\Modules\UserManagement\Application\EnsurePersonalProfileForUser;
use InvalidArgumentException;

class CreatePersonalProfileFromRegistration
{
    public function __construct(private readonly EnsurePersonalProfileForUser $profiles) {}

    public function handle(UserRegistrationCompleted $event): void
    {
        if ($event->user_id < 1) {
            throw new InvalidArgumentException('The event contains an invalid account ID.');
        }

        if ($event->occurred_at->getTimezone()->getName() !== 'UTC') {
            throw new InvalidArgumentException('The event timestamp must use the canonical UTC timezone.');
        }

        $this->profiles->execute($event->user_id);
    }
}
