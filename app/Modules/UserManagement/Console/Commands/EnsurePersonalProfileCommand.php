<?php

namespace App\Modules\UserManagement\Console\Commands;

use App\Modules\UserManagement\Application\EnsurePersonalProfileForUser;
use App\Modules\UserManagement\Domain\PersonalProfileProvisioningResult;
use App\Modules\UserManagement\Domain\ReferencedAccountNotFound;
use App\Modules\UserManagement\Infrastructure\Logging\RegistrationProfileFailureLogger;
use Illuminate\Console\Command;
use Throwable;

class EnsurePersonalProfileCommand extends Command
{
    protected $signature = 'usermanagement:ensure-personal-profile {user_id}';

    protected $description = 'Safely ensure that an Identity account has a Personal Profile';

    public function handle(EnsurePersonalProfileForUser $profiles, RegistrationProfileFailureLogger $logger): int
    {
        $rawUserId = (string) $this->argument('user_id');
        $userId = ctype_digit($rawUserId) ? filter_var($rawUserId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        if ($userId === false) {
            $this->line('failed');

            return self::INVALID;
        }

        try {
            $result = $profiles->execute($userId);

            if ($result === PersonalProfileProvisioningResult::Created) {
                $this->line('created');

                return self::SUCCESS;
            }

            $this->line('already_present');

            return self::SUCCESS;
        } catch (ReferencedAccountNotFound $exception) {
            try {
                $logger->warning(
                    eventName: 'usermanagement.personal_profile_recovery_account_not_found',
                    source: 'user_command',
                    userId: $userId,
                    occurredAt: null,
                    failureCategory: 'referenced_identity_account_not_found',
                );
            } catch (Throwable) {
                // Logging failure must not replace the safe command result.
            }

            $this->line('account_not_found');

            return self::FAILURE;
        } catch (Throwable $exception) {
            try {
                $logger->error(
                    eventName: 'usermanagement.personal_profile_recovery_failed',
                    source: 'user_command',
                    userId: $userId,
                    occurredAt: null,
                    exception: $exception,
                    failureCategory: 'profile_provisioning_failed',
                );
            } catch (Throwable) {
                // Command failure reporting must not expose sensitive details.
            }

            $this->line('failed');

            return self::FAILURE;
        }
    }
}
