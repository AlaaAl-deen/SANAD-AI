<?php

namespace App\Modules\UserManagement\Infrastructure\Persistence;

use App\Modules\UserManagement\Domain\PersonalProfileProvisioningResult;
use App\Modules\UserManagement\Domain\PersonalProfileRepository;
use App\Modules\UserManagement\Domain\ReferencedAccountNotFound;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class EloquentPersonalProfileRepository implements PersonalProfileRepository
{
    public function ensureForUser(int $userId): PersonalProfileProvisioningResult
    {
        try {
            return DB::transaction(function () use ($userId): PersonalProfileProvisioningResult {
                if (PersonalProfile::query()->where('user_id', $userId)->exists()) {
                    return PersonalProfileProvisioningResult::AlreadyPresent;
                }

                $now = Carbon::now('UTC');
                $profile = new PersonalProfile;
                $profile->forceFill([
                    'user_id' => $userId,
                    'profile_completion_status' => 'incomplete',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->save();

                return PersonalProfileProvisioningResult::Created;
            });
        } catch (QueryException $exception) {
            if ($this->isUserAssociationUniqueViolation($exception)) {
                if (PersonalProfile::query()->where('user_id', $userId)->exists()) {
                    return PersonalProfileProvisioningResult::AlreadyPresent;
                }
            }

            if ($this->isUserAccountForeignKeyViolation($exception)) {
                throw new ReferencedAccountNotFound($exception);
            }

            throw $exception;
        }
    }

    private function isUserAssociationUniqueViolation(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        return match (DB::connection()->getDriverName()) {
            'mysql' => $driverCode === 1062
                && str_contains($message, 'personal_profiles_user_id_unique'),
            'sqlite' => $driverCode === 19
                && preg_match('/UNIQUE constraint failed:\s*personal_profiles\.user_id/i', $message) === 1,
            default => false,
        };
    }

    private function isUserAccountForeignKeyViolation(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        return match (DB::connection()->getDriverName()) {
            'mysql' => $driverCode === 1452
                && str_contains($message, 'personal_profiles_user_id_foreign'),
            'sqlite' => $driverCode === 19
                && str_contains($message, 'FOREIGN KEY constraint failed')
                && str_contains(strtolower($exception->getSql()), 'personal_profiles')
                && str_contains(strtolower($exception->getSql()), 'user_id'),
            default => false,
        };
    }
}
