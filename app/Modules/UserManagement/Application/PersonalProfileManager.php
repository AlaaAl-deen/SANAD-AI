<?php

namespace App\Modules\UserManagement\Application;

use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditCategory;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Domain\ProfileCompletionUnavailable;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\ProfilePhoneNumber;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PersonalProfileManager
{
    public function __construct(
        private readonly InitialRoleSelectionContract $roleSelections,
        private readonly AuditRecorder $audit,
    ) {}

    public function getForUser(int $userId): PersonalProfile
    {
        return PersonalProfile::query()
            ->where('user_id', $userId)
            ->with(['phoneNumbers', 'roleSelections'])
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $roles
     */
    public function updateForUser(int $userId, array $attributes, ?array $roles = null): PersonalProfile
    {
        [$profile, $eventType] = DB::transaction(function () use ($userId, $attributes, $roles): array {
            $profile = PersonalProfile::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            $previousStatus = $profile->profile_completion_status;
            $profile->fill($attributes);

            if ($roles !== null) {
                try {
                    $this->roleSelections->replaceForProfile((int) $profile->getKey(), $roles);
                } catch (ValidationException $exception) {
                    throw $exception;
                } catch (Throwable $exception) {
                    throw new ProfileCompletionUnavailable($exception);
                }
            }

            $requiredFieldChanged = array_intersect(
                ['full_name', 'date_of_birth', 'gender'],
                array_keys($attributes),
            ) !== [];

            if ($requiredFieldChanged || $roles !== null) {
                $complete = $this->hasRequiredPersonalInformation($profile);

                if ($complete) {
                    try {
                        $complete = $this->roleSelections->hasValidInitialSelectionForCompletion((int) $profile->getKey());
                    } catch (Throwable $exception) {
                        throw new ProfileCompletionUnavailable($exception);
                    }
                }

                $profile->profile_completion_status = $complete ? 'complete' : 'incomplete';

                if ($complete && $profile->role_selection_locked_at === null) {
                    $profile->role_selection_locked_at = Carbon::now('UTC');
                }
            }

            $changed = $profile->isDirty();

            if ($changed) {
                $profile->save();
            }

            $eventType = null;

            if ($changed) {
                $eventType = $previousStatus !== 'complete' && $profile->profile_completion_status === 'complete'
                    ? 'usermanagement.personal_profile.completed'
                    : 'usermanagement.personal_profile.updated';
            }

            return [$profile, $eventType];
        });

        if ($eventType !== null) {
            $this->recordAudit(
                userId: $userId,
                eventType: $eventType,
                subjectType: 'personal_profile',
                subjectId: (int) $profile->getKey(),
            );
        }

        return $profile->load(['phoneNumbers', 'roleSelections']);
    }

    public function addPhoneNumber(int $userId, string $phoneNumber): ProfilePhoneNumber
    {
        $phone = $this->withDuplicatePhoneMapping(fn (): ProfilePhoneNumber => DB::transaction(function () use ($userId, $phoneNumber): ProfilePhoneNumber {
            $profile = $this->ownedProfile($userId)->lockForUpdate()->firstOrFail();
            $phone = new ProfilePhoneNumber;
            $phone->phone_number = $phoneNumber;
            $profile->phoneNumbers()->save($phone);

            return $phone;
        }));

        $this->recordAudit($userId, 'usermanagement.profile_phone_number.added', 'profile_phone_number', (int) $phone->getKey());

        return $phone;
    }

    public function updatePhoneNumber(int $userId, int $phoneId, string $phoneNumber): ProfilePhoneNumber
    {
        [$phone, $changed] = $this->withDuplicatePhoneMapping(fn (): array => DB::transaction(function () use ($userId, $phoneId, $phoneNumber): array {
            $profile = $this->ownedProfile($userId)->lockForUpdate()->firstOrFail();
            $phone = $profile->phoneNumbers()->whereKey($phoneId)->lockForUpdate()->firstOrFail();
            $phone->phone_number = $phoneNumber;
            $changed = $phone->isDirty('phone_number');

            if ($changed) {
                $phone->save();
            }

            return [$phone, $changed];
        }));

        if ($changed) {
            $this->recordAudit($userId, 'usermanagement.profile_phone_number.updated', 'profile_phone_number', (int) $phone->getKey());
        }

        return $phone;
    }

    public function deletePhoneNumber(int $userId, int $phoneId): void
    {
        $deletedPhoneId = DB::transaction(function () use ($userId, $phoneId): int {
            $profile = $this->ownedProfile($userId)->lockForUpdate()->firstOrFail();
            $phone = $profile->phoneNumbers()->whereKey($phoneId)->lockForUpdate()->firstOrFail();
            $deletedId = (int) $phone->getKey();
            $phone->delete();

            return $deletedId;
        });

        $this->recordAudit($userId, 'usermanagement.profile_phone_number.deleted', 'profile_phone_number', $deletedPhoneId);
    }

    private function ownedProfile(int $userId): \Illuminate\Database\Eloquent\Builder
    {
        return PersonalProfile::query()->where('user_id', $userId);
    }

    private function hasRequiredPersonalInformation(PersonalProfile $profile): bool
    {
        return is_string($profile->full_name)
            && trim($profile->full_name) !== ''
            && $profile->date_of_birth !== null
            && in_array($profile->gender, ['male', 'female'], true);
    }

    private function withDuplicatePhoneMapping(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (QueryException $exception) {
            if ($this->isSameProfileDuplicatePhone($exception)) {
                throw ValidationException::withMessages([
                    'phone_number' => 'This phone number is already listed on your profile.',
                ]);
            }

            throw $exception;
        }
    }

    private function isSameProfileDuplicatePhone(QueryException $exception): bool
    {
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);
        $message = (string) ($exception->errorInfo[2] ?? $exception->getMessage());

        return match (DB::connection()->getDriverName()) {
            'mysql' => $driverCode === 1062
                && str_contains($message, 'profile_phone_numbers_profile_phone_unique'),
            'sqlite' => $driverCode === 19
                && preg_match('/UNIQUE constraint failed:\s*profile_phone_numbers\.personal_profile_id,\s*profile_phone_numbers\.phone_number/i', $message) === 1,
            default => false,
        };
    }

    private function recordAudit(int $userId, string $eventType, string $subjectType, int $subjectId): void
    {
        try {
            $this->audit->record(new AuditEvent(
                eventType: $eventType,
                category: AuditCategory::General,
                actorType: AuditEvent::ACTOR_USER,
                actorId: $userId,
                subjectType: $subjectType,
                subjectId: $subjectId,
                occurredAt: Carbon::now('UTC')->toDateTimeImmutable(),
            ));
        } catch (Throwable $exception) {
            try {
                Log::channel(config('audit.operations_channel', 'operations'))->error('usermanagement.audit_event_failed', [
                    'actor_id' => $userId,
                    'event_type' => $eventType,
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
                // Audit diagnostics must not change the committed profile result.
            }
        }
    }
}
