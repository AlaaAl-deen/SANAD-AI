<?php

namespace App\Modules\CareNetwork\Domain;

enum CareRelationshipStatus: string
{
    case Active = 'ACTIVE';
    case Terminated = 'TERMINATED';
}
