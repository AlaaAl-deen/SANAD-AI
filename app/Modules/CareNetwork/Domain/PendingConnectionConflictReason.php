<?php

namespace App\Modules\CareNetwork\Domain;

enum PendingConnectionConflictReason: string
{
    case PendingRequest = 'pending_request';
    case ExistingRelationship = 'existing_relationship';
}
