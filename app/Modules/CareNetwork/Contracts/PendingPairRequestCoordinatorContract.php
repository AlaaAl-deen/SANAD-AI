<?php

namespace App\Modules\CareNetwork\Contracts;

use App\Modules\CareNetwork\Models\CareConnectionPair;
use DateTimeInterface;

interface PendingPairRequestCoordinatorContract
{
    public function lockPair(int $patientProfileId, int $caregiverUserId): CareConnectionPair;

    public function hasPendingRequest(CareConnectionPair $pair): bool;

    public function claim(CareConnectionPair $pair, string $direction, int $requestId, DateTimeInterface $expiresAt): void;

    public function release(CareConnectionPair $pair, string $direction, int $requestId): void;
}
