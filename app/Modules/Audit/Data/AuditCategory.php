<?php

namespace App\Modules\Audit\Data;

enum AuditCategory: string
{
    case Security = 'security';
    case Medical = 'medical';
    case Operational = 'operational';
    case General = 'general';
}
