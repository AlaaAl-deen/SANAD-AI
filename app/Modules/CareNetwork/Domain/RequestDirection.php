<?php

namespace App\Modules\CareNetwork\Domain;

enum RequestDirection: string
{
    case Invitation = 'invitation';
    case CaregiverRequest = 'caregiver_request';
}
