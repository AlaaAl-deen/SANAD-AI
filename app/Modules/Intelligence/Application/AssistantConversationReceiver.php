<?php

namespace App\Modules\Intelligence\Application;

use Illuminate\Contracts\Auth\Authenticatable;

/** Request-scoped entry point shared by HTTP and first-party integrations. */
interface AssistantConversationReceiver
{
    /** @param array{message: string, start_date?: string, end_date?: string, timezone?: string, context_token?: string} $input
     *  @return array<string, mixed>
     */
    public function receive(Authenticatable $principal, int $patientId, array $input): array;
}
