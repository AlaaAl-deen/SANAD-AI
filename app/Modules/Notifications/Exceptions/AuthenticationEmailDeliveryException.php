<?php

namespace App\Modules\Notifications\Exceptions;

use RuntimeException;

/**
 * Fixed, data-free delivery failure.
 *
 * The original transport exception is intentionally discarded: SMTP errors
 * can contain the recipient, server response, or request context, and the
 * framework writes the final exception text to failed_jobs in plaintext.
 */
final class AuthenticationEmailDeliveryException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Authentication email delivery failed.');
    }
}
