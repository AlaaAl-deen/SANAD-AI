<?php

namespace App\Modules\UserManagement\Domain;

use RuntimeException;

class PatientNumberSequenceExhausted extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The patient number sequence has reached its approved maximum.');
    }
}
