<?php

namespace App\Modules\Intelligence\Exceptions;

use RuntimeException;

final class AssistantTurnDeadlineExceededException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Assistant turn deadline exceeded.');
    }
}
