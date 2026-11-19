<?php

namespace App\Modules\CareNetwork\Application;

use App\Modules\CareNetwork\Contracts\PendingPairRequestCoordinatorContract;
use App\Modules\CareNetwork\Domain\CareRelationshipStatus;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Models\CareConnectionPair;
use App\Modules\CareNetwork\Models\CareRelationship;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class PendingPairRequestCoordinator implements PendingPairRequestCoordinatorContract
{
    public function lockPair(int $patientProfileId, int $caregiverUserId): CareConnectionPair
    {
        $this->requireTransaction();

        if ($patientProfileId < 1 || $caregiverUserId < 1) {
            throw new InvalidArgumentException('A valid patient and caregiver are required.');
        }

        DB::table('care_connection_pairs')->insertOrIgnore([
            'patient_profile_id' => $patientProfileId,
            'caregiver_user_id' => $caregiverUserId,
            'created_at' => Carbon::now('UTC'),
            'updated_at' => Carbon::now('UTC'),
        ]);

        return CareConnectionPair::query()
            ->where('patient_profile_id', $patientProfileId)
            ->where('caregiver_user_id', $caregiverUserId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function hasPendingRequest(CareConnectionPair $pair): bool
    {
        $this->requireTransaction();

        if ($pair->pending_request_id === null || $pair->pending_request_direction === null) {
            return false;
        }

        if ($pair->pending_expires_at !== null && $pair->pending_expires_at->lte(Carbon::now('UTC'))) {
            $this->clear($pair);

            return false;
        }

        return true;
    }

    public function claim(CareConnectionPair $pair, string $direction, int $requestId, DateTimeInterface $expiresAt): void
    {
        $this->requireTransaction();

        if (! in_array($direction, array_column(RequestDirection::cases(), 'value'), true) || $requestId < 1) {
            throw new InvalidArgumentException('The pending request identity is invalid.');
        }
        if ($this->hasPendingRequest($pair)) {
            throw new LogicException('A pending request already exists for this patient-caregiver pair.');
        }
        if (CareRelationship::query()
            ->where('patient_profile_id', $pair->patient_profile_id)
            ->where('caregiver_user_id', $pair->caregiver_user_id)
            ->where('status', CareRelationshipStatus::Active->value)
            ->exists()) {
            throw new LogicException('A care relationship already exists for this patient-caregiver pair.');
        }

        $pair->forceFill([
            'pending_request_direction' => $direction,
            'pending_request_id' => $requestId,
            'pending_expires_at' => $expiresAt,
        ])->save();
    }

    public function release(CareConnectionPair $pair, string $direction, int $requestId): void
    {
        $this->requireTransaction();

        if ($pair->pending_request_direction === $direction
            && (int) $pair->pending_request_id === $requestId) {
            $this->clear($pair);
        }
    }

    private function clear(CareConnectionPair $pair): void
    {
        $pair->forceFill([
            'pending_request_direction' => null,
            'pending_request_id' => null,
            'pending_expires_at' => null,
        ])->save();
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Pair reservation operations require an open transaction.');
        }
    }
}
