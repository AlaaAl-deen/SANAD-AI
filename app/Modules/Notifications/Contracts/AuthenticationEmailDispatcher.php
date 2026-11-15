<?php

namespace App\Modules\Notifications\Contracts;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;

/**
 * Public boundary between Identity and Notifications.
 *
 * A successful call means the message was accepted for delivery, not that it
 * was delivered. Identity keeps ownership of tokens, eligibility, and resend
 * policy.
 */
interface AuthenticationEmailDispatcher
{
    public function send(AuthenticationEmailMessage $message): void;
}
