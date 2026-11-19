<?php

namespace Tests\MySql\Audit;

use App\Models\User;
use App\Modules\AccessControl\Application\RoleAssignmentManager;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\Audit\Services\FailOpenAuditRecorder;
use App\Modules\CareNetwork\Domain\RequestDirection;
use App\Modules\CareNetwork\Events\CareInvitationCreated;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\MySqlIntegrationTestCase;

class CrossModuleAuditIntegrationTest extends MySqlIntegrationTestCase
{
    use DatabaseMigrations;

    public function test_access_control_changes_are_audited_with_trusted_actor_and_subject(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();
        $this->actingAs($actor);
        $manager = app(RoleAssignmentManager::class);
        $manager->createRole('wp08-review-operator');
        $manager->assignPermissionToRole('wp08-review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->assignRoleToAccount($target, 'wp08-review-operator');
        $manager->removePermissionFromRole('wp08-review-operator', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $manager->removeRoleFromAccount($target, 'wp08-review-operator');

        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'accesscontrol.role.created',
            'actor_type' => 'user',
            'actor_id' => $actor->id,
            'subject_type' => 'role',
        ]);
        $permissionAudit = DB::table('audit_logs')
            ->where('event_type', 'accesscontrol.permission.assigned')
            ->where('actor_id', $actor->id)
            ->where('subject_type', 'role')
            ->first();
        $this->assertNotNull($permissionAudit);
        $this->assertSame(ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY, json_decode($permissionAudit->metadata, true)['reason_code']);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'accesscontrol.role.assigned',
            'actor_id' => $actor->id,
            'subject_type' => 'user',
            'subject_id' => (string) $target->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'accesscontrol.permission.removed',
            'actor_id' => $actor->id,
            'subject_type' => 'role',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'accesscontrol.role.removed',
            'actor_id' => $actor->id,
            'subject_type' => 'user',
            'subject_id' => (string) $target->id,
        ]);

        $systemAdministrator = User::factory()->create();
        $manager->provisionInitialSystemAdministrator($systemAdministrator);
        $systemAdminRoleId = DB::table('roles')->where('name', 'system_admin')->value('id');
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'accesscontrol.role.assigned',
            'actor_id' => $actor->id,
            'subject_type' => 'user',
            'subject_id' => (string) $systemAdministrator->id,
        ]);
        $this->assertSame(count(ApprovedPermission::ALL), DB::table('audit_logs')
            ->where('event_type', 'accesscontrol.permission.assigned')
            ->where('subject_id', (string) $systemAdminRoleId)->count());
    }

    public function test_care_network_audit_is_after_commit_and_absent_after_rollback(): void
    {
        $event = new CareInvitationCreated(907, 902, RequestDirection::Invitation->value, 901, 55, 902);

        try {
            DB::transaction(function () use ($event): void {
                event($event);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // The test intentionally rolls back the business transaction.
        }

        $this->assertDatabaseMissing('audit_logs', ['event_type' => 'carenetwork.invitation.created', 'subject_id' => '907']);

        DB::transaction(fn () => event($event));

        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'carenetwork.invitation.created',
            'actor_type' => 'user',
            'actor_id' => 901,
            'subject_type' => 'care_invitation',
            'subject_id' => '907',
        ]);
    }

    public function test_audit_failure_does_not_fail_the_access_control_operation(): void
    {
        $this->app->instance(AuditRecorder::class, new FailOpenAuditRecorder(new class implements AuditRecorder
        {
            public function record(AuditEvent $event): void
            {
                throw new RuntimeException('sensitive failure detail must not escape');
            }
        }));

        $role = app(RoleAssignmentManager::class)->createRole('wp08-fail-open-role');

        $this->assertSame('wp08-fail-open-role', $role->name);
        $this->assertDatabaseHas('roles', ['name' => 'wp08-fail-open-role']);
        $this->assertDatabaseCount('audit_logs', 0);
    }
}
