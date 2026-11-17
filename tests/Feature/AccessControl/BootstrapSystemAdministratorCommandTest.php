<?php

namespace Tests\Feature\AccessControl;

use App\Models\User;
use App\Modules\AccessControl\Application\RoleAssignmentManager;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BootstrapSystemAdministratorCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_provisions_an_existing_active_verified_account_with_only_approved_permissions(): void
    {
        $account = User::factory()->create(['status' => 'active']);
        $originalEmail = $account->email;
        $originalPassword = $account->password;
        $originalVerifiedAt = $account->email_verified_at;

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])
            ->expectsOutput('Initial system administrator access was provisioned successfully.')
            ->assertExitCode(0);

        $roleId = DB::table('roles')->where('name', 'system_admin')->value('id');
        $assignedPermissionNames = DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('role_permissions.role_id', $roleId)
            ->orderBy('permissions.name')
            ->pluck('permissions.name')
            ->all();

        $expectedPermissionNames = ApprovedPermission::ALL;
        sort($expectedPermissionNames);
        $this->assertSame($expectedPermissionNames, $assignedPermissionNames);
        $this->assertContains(ApprovedPermission::AUDIT_HISTORY_VIEW, $assignedPermissionNames);
        $this->assertSame(1, DB::table('account_roles')->where('user_id', $account->getKey())->where('role_id', $roleId)->count());
        $account->refresh();
        $this->assertSame($originalEmail, $account->email);
        $this->assertSame($originalPassword, $account->password);
        $this->assertEquals($originalVerifiedAt, $account->email_verified_at);
        $this->assertSame('active', $account->status);
    }

    public function test_it_rejects_a_nonexistent_account_without_creating_access_control_records(): void
    {
        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => 'missing@example.test'])
            ->expectsOutput('No eligible existing account was found.')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('roles')->count());
        $this->assertSame(0, DB::table('role_permissions')->count());
        $this->assertSame(0, DB::table('account_roles')->count());
    }

    public function test_it_rejects_an_inactive_account(): void
    {
        $account = User::factory()->create(['status' => 'inactive']);

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])
            ->expectsOutput('The account is not active.')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('roles')->count());
    }

    public function test_it_rejects_an_account_with_unverified_email(): void
    {
        $account = User::factory()->unverified()->create(['status' => 'active']);

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])
            ->expectsOutput('The account email is not verified.')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('roles')->count());
    }

    public function test_repeated_execution_is_idempotent(): void
    {
        $account = User::factory()->create(['status' => 'active']);

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])->assertExitCode(0);
        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])->assertExitCode(0);

        $this->assertSame(1, DB::table('roles')->where('name', 'system_admin')->count());
        $this->assertSame(count(ApprovedPermission::ALL), DB::table('role_permissions')->count());
        $this->assertSame(1, DB::table('account_roles')->count());
    }

    public function test_reexecution_synchronizes_a_previously_provisioned_system_admin_with_audit_history_permission(): void
    {
        $account = User::factory()->create(['status' => 'active']);
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('system_admin');

        foreach (array_values(array_filter(
            ApprovedPermission::ALL,
            static fn (string $permission): bool => $permission !== ApprovedPermission::AUDIT_HISTORY_VIEW,
        )) as $permission) {
            $manager->assignPermissionToRole('system_admin', $permission);
        }
        $manager->assignRoleToAccount($account, 'system_admin');

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])->assertExitCode(0);
        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])->assertExitCode(0);

        $this->assertSame(1, DB::table('permissions')->where('name', ApprovedPermission::AUDIT_HISTORY_VIEW)->count());
        $this->assertSame(count(ApprovedPermission::ALL), DB::table('role_permissions')->count());
        $this->assertSame(1, DB::table('role_permissions')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('permissions.name', ApprovedPermission::AUDIT_HISTORY_VIEW)
            ->count());
    }

    public function test_another_account_cannot_become_a_second_initial_system_administrator(): void
    {
        $firstAccount = User::factory()->create(['status' => 'active']);
        $secondAccount = User::factory()->create(['status' => 'active']);

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $firstAccount->email])->assertExitCode(0);
        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $secondAccount->email])
            ->expectsOutput('Provisioning failed. No changes were committed.')
            ->assertExitCode(1);

        $this->assertSame(1, DB::table('account_roles')->count());
    }

    public function test_database_failure_rolls_back_every_access_control_mutation(): void
    {
        $account = User::factory()->create(['status' => 'active']);
        DB::unprepared("CREATE TRIGGER fail_bootstrap_account_role BEFORE INSERT ON account_roles BEGIN SELECT RAISE(ABORT, 'forced test failure'); END;");

        $this->artisan('sanad:access-control:bootstrap-admin', ['email' => $account->email])
            ->expectsOutput('Provisioning failed. No changes were committed.')
            ->assertExitCode(1);

        $this->assertSame(0, DB::table('roles')->where('name', 'system_admin')->count());
        $this->assertSame(0, DB::table('role_permissions')->count());
        $this->assertSame(0, DB::table('account_roles')->count());
    }
}
