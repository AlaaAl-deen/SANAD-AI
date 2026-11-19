<?php

namespace App\Modules\CareNetwork\Domain;

use RuntimeException;

final class CareRelationshipNotActive extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The care relationship is no longer active.');
    }
}
