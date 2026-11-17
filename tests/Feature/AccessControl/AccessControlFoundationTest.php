<?php

namespace Tests\Feature\AccessControl;

use App\Models\User;
use App\Modules\AccessControl\Application\RoleAssignmentManager;
use App\Modules\AccessControl\Contracts\PermissionCheckContract;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class AccessControlFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_approved_permission_identifiers_are_registered_without_default_roles(): void
    {
        $this->assertSame(ApprovedPermission::ALL, DB::table('permissions')->orderBy('id')->pluck('name')->all());
        $this->assertSame(0, DB::table('roles')->count());
        $this->assertSame(0, DB::table('account_roles')->count());
        $this->assertInstanceOf(PermissionCheckContract::class, app(PermissionCheckContract::class));
    }

    public function test_known_permission_is_granted_only_through_role_and_account_assignments(): void
    {
        $user = User::factory()->create();
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');
        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($user, 'review-operator');

        $this->actingAs($user);
        $this->assertTrue(app(PermissionCheckContract::class)->allows($user, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY));
    }

    public function test_permission_is_denied_when_account_has_no_required_assignment(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->assertFalse(app(PermissionCheckContract::class)->allows($user, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY));
    }

    public function test_a_principal_different_from_the_authenticated_application_context_is_denied(): void
    {
        $assignedAccount = User::factory()->create();
        $otherAccount = User::factory()->create();
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');
        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($assignedAccount, 'review-operator');
        $this->actingAs($otherAccount);

        $this->assertFalse(app(PermissionCheckContract::class)->allows($assignedAccount, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY));
    }

    public function test_unknown_permission_is_denied_even_when_the_principal_has_an_assignment(): void
    {
        $user = User::factory()->create();
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');
        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($user, 'review-operator');
        $this->actingAs($user);

        $this->assertFalse(app(PermissionCheckContract::class)->allows($user, 'usermanagement.superuser.*'));
    }

    public function test_missing_or_unpersisted_principal_is_denied(): void
    {
        $user = User::factory()->create();
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');
        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($user, 'review-operator');
        $checker = app(PermissionCheckContract::class);

        Auth::logout();
        $this->assertFalse($checker->allows(null, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY));

        $this->actingAs($user);
        $unpersisted = new User;
        $unpersisted->setAttribute('id', $user->getKey());
        $this->assertFalse($checker->allows($unpersisted, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY));
    }

    public function test_patient_and_caregiver_profile_role_selections_do_not_grant_access_control_permissions(): void
    {
        $manager = app(PermissionCheckContract::class);
        $roles = app(InitialRoleSelectionContract::class);

        foreach (['patient', 'caregiver'] as $selectedRole) {
            $user = User::factory()->create();
            $profile = PersonalProfile::query()->create([
                'user_id' => $user->getKey(),
                'profile_completion_status' => 'incomplete',
            ]);
            $roles->replaceForProfile((int) $profile->getKey(), [$selectedRole]);
            $this->actingAs($user);

            $this->assertFalse($manager->allows($user, ApprovedPermission::PATIENT_PROFILES_VIEW_ANY));
        }
    }

    public function test_permission_provider_failure_fails_closed(): void
    {
        $user = User::factory()->create();
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');
        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($user, 'review-operator');
        $this->actingAs($user);
        Schema::drop('role_permissions');
        Log::shouldReceive('channel')->andThrow(new \RuntimeException('diagnostics unavailable'));

        $this->assertFalse(app(PermissionCheckContract::class)->allows($user, ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY));
    }

    public function test_role_permission_and_account_role_assignments_are_idempotent_and_revocable(): void
    {
        $user = User::factory()->create();
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');

        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignPermissionToRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($user, 'review-operator');
        $manager->assignRoleToAccount($user, 'review-operator');

        $this->assertSame(1, DB::table('role_permissions')->count());
        $this->assertSame(1, DB::table('account_roles')->count());

        $manager->removePermissionFromRole('review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->removeRoleFromAccount($user, 'review-operator');

        $this->assertSame(0, DB::table('role_permissions')->count());
        $this->assertSame(0, DB::table('account_roles')->count());
    }

    public function test_unapproved_permission_cannot_be_assigned_to_a_role(): void
    {
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');

        $this->expectException(InvalidArgumentException::class);
        $manager->assignPermissionToRole('review-operator', 'usermanagement.all_access');
    }

    public function test_audit_history_permission_is_reserved_for_the_system_administrator_role(): void
    {
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');

        try {
            $manager->assignPermissionToRole('review-operator', ApprovedPermission::AUDIT_HISTORY_VIEW);
            $this->fail('Audit history permission must not be assigned to ordinary roles.');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, DB::table('role_permissions')->count());
        }
    }

    public function test_non_persisted_account_cannot_receive_a_role(): void
    {
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('review-operator');

        $this->expectException(InvalidArgumentException::class);
        $manager->assignRoleToAccount(new User, 'review-operator');
    }

    public function test_account_role_foreign_key_and_pair_uniqueness_are_enforced(): void
    {
        $role = app(RoleAssignmentManager::class)->createRole('review-operator');

        try {
            DB::table('account_roles')->insert(['user_id' => 999999, 'role_id' => $role->getKey()]);
            $this->fail('Account-role assignments must reference an existing account.');
        } catch (QueryException) {
            $this->assertSame(0, DB::table('account_roles')->count());
        }

        $user = User::factory()->create();
        app(RoleAssignmentManager::class)->assignRoleToAccount($user, 'review-operator');

        try {
            DB::table('account_roles')->insert(['user_id' => $user->getKey(), 'role_id' => $role->getKey()]);
            $this->fail('Duplicate account-role pairs must be rejected.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('account_roles')->count());
        }
    }

    public function test_access_control_module_does_not_depend_on_identity_or_profile_internals(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path('Modules/AccessControl'), \FilesystemIterator::SKIP_DOTS));
        $forbidden = [
            'App\\Modules\\Identity\\Models',
            'App\\Modules\\Identity\\Services',
            'App\\Modules\\UserManagement',
            'personal_profile_role_selections',
        ];

        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());
            foreach ($forbidden as $needle) {
                $this->assertStringNotContainsString($needle, $contents, "Unexpected AccessControl dependency [{$needle}] in {$file->getPathname()}");
            }
            $this->assertDoesNotMatchRegularExpression(
                '/(?:DB|Schema)::(?:table|hasTable|create)\s*\(\s*[\'"](?:personal_profiles|patient_profiles|caregiver_profiles)[\'"]/',
                $contents,
                "AccessControl must not access profile persistence directly in {$file->getPathname()}",
            );
        }

        $this->assertTrue(true);
    }
}
