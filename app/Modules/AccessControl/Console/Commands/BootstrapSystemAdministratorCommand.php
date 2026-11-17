<?php

namespace App\Modules\AccessControl\Console\Commands;

use App\Modules\AccessControl\Application\RoleAssignmentManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Facades\Auth;
use Throwable;

class BootstrapSystemAdministratorCommand extends Command
{
    protected $signature = 'sanad:access-control:bootstrap-admin {email : Email address of the existing account}';

    protected $description = 'Provision the initial system administrator for an eligible existing account';

    public function handle(RoleAssignmentManager $roleAssignments): int
    {
        try {
            $guardName = (string) config('auth.defaults.guard');
            $provider = Auth::guard($guardName)->getProvider();

            if (! $provider instanceof UserProvider) {
                $this->error('Provisioning failed because the configured account provider is unavailable.');

                return self::FAILURE;
            }

            $account = $provider->retrieveByCredentials(['email' => trim((string) $this->argument('email'))]);
        } catch (Throwable) {
            $this->error('Provisioning failed while checking the existing account.');

            return self::FAILURE;
        }

        if (! $account instanceof Authenticatable || ! method_exists($account, 'getAttribute')) {
            $this->error('No eligible existing account was found.');

            return self::FAILURE;
        }

        if ($account->getAttribute('status') !== 'active') {
            $this->error('The account is not active.');

            return self::FAILURE;
        }

        if ($account->getAttribute('email_verified_at') === null) {
            $this->error('The account email is not verified.');

            return self::FAILURE;
        }

        try {
            $roleAssignments->provisionInitialSystemAdministrator($account);
        } catch (Throwable) {
            $this->error('Provisioning failed. No changes were committed.');

            return self::FAILURE;
        }

        $this->info('Initial system administrator access was provisioned successfully.');

        return self::SUCCESS;
    }
}
