<?php

namespace App\Modules\Notifications\Domain;

enum NotificationRecipientRecoveryStatus: string
{
    case NotFound = 'not_found';
    case Matched = 'matched';
    case TypeMismatch = 'type_mismatch';
    case Ambiguous = 'ambiguous';
}
