<?php

namespace App\Modules\Intelligence\Exceptions;

use RuntimeException;

final class AnalyticsProcessingTimeoutException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Analytics service request failed.');
    }
}
