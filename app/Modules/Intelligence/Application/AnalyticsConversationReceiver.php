<?php

namespace App\Modules\Intelligence\Application;

use Illuminate\Contracts\Auth\Authenticatable;

interface AnalyticsConversationReceiver
{
    /** @param array{period: string, timezone: string, include_comparison: bool} $selection
     *  @return array<string, mixed>
     */
    public function analyze(Authenticatable $principal, int $patientProfileId, array $selection): array;
}
