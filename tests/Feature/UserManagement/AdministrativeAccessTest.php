<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\AccessControl\Application\RoleAssignmentManager;
use App\Modules\AccessControl\Permissions\ApprovedPermission;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class AdministrativeAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_administrator_can_search_each_profile_type_without_phone_values_in_results(): void
    {
        $admin = $this->systemAdministrator();
        $profile = $this->personalProfile('Casey Example');
        $profile->phoneNumbers()->create(['phone_number' => '+15551234567']);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $profile->getKey(),
            'patient_number' => 'PAT-000021',
            'created_by_user_id' => $admin->getKey(),
        ]);
        $caregiver = CaregiverProfile::query()->create(['personal_profile_id' => $profile->getKey()]);

        $this->actingAs($admin)
            ->getJson(route('usermanagement.admin.personal-profiles.index', ['q' => 'Casey']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $profile->getKey())
            ->assertJsonMissing(['phone_number' => '+15551234567']);

        $this->getJson(route('usermanagement.admin.patient-profiles.index', ['q' => 'PAT-000021']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $patient->getKey())
            ->assertJsonMissingPath('data.0.date_of_birth')
            ->assertJsonMissingPath('data.0.gender')
            ->assertJsonMissing(['phone_number' => '+15551234567']);

        $this->getJson(route('usermanagement.admin.caregiver-profiles.index', ['q' => 'Casey']))
            ->assertOk()
            ->assertJsonPath('data.0.id', $caregiver->getKey());
    }

    public function test_search_validates_pagination_and_denies_users_without_the_required_permission(): void
    {
        $ordinary = User::factory()->create(['status' => 'active']);

        $this->actingAs($ordinary)
            ->getJson(route('usermanagement.admin.personal-profiles.index'))
            ->assertForbidden();

        $admin = $this->systemAdministrator();
        $this->actingAs($admin)
            ->getJson(route('usermanagement.admin.patient-profiles.index', ['per_page' => 101]))
            ->assertUnprocessable();
    }

    public function test_each_profile_search_requires_its_own_exact_permission(): void
    {
        $viewer = User::factory()->create(['status' => 'active']);
        $roles = app(RoleAssignmentManager::class);
        $roles->createRole('personal-profile-viewer');
        $roles->assignPermissionToRole('personal-profile-viewer', ApprovedPermission::PERSONAL_PROFILES_VIEW_ANY);
        $roles->assignRoleToAccount($viewer, 'personal-profile-viewer');

        $this->actingAs($viewer)
            ->getJson(route('usermanagement.admin.personal-profiles.index'))
            ->assertOk();
        $this->getJson(route('usermanagement.admin.patient-profiles.index'))->assertForbidden();
        $this->getJson(route('usermanagement.admin.caregiver-profiles.index'))->assertForbidden();
        $this->getJson(route('audit.admin.history.index'))->assertForbidden();
    }

    public function test_authorized_details_are_read_only_and_protected_attributes_cannot_be_edited(): void
    {
        $admin = $this->systemAdministrator();
        $profile = $this->personalProfile('Read Only Person');
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $profile->getKey(),
            'patient_number' => 'PAT-000022',
            'created_by_user_id' => $admin->getKey(),
        ]);
        $caregiver = CaregiverProfile::query()->create(['personal_profile_id' => $profile->getKey()]);

        $this->actingAs($admin)
            ->getJson(route('usermanagement.admin.personal-profiles.show', $profile->getKey()))
            ->assertOk()
            ->assertJsonPath('personal_profile.full_name', 'Read Only Person');
        $this->getJson(route('usermanagement.admin.patient-profiles.show', $patient->getKey()))
            ->assertOk()
            ->assertJsonPath('patient_profile.patient_number', 'PAT-000022');
        $this->getJson(route('usermanagement.admin.caregiver-profiles.show', $caregiver->getKey()))
            ->assertOk()
            ->assertJsonPath('caregiver_profile.id', $caregiver->getKey());

        $this->putJson(route('usermanagement.admin.personal-profiles.show', $profile->getKey()), ['full_name' => 'Changed'])
            ->assertStatus(405);
        $this->putJson(route('usermanagement.admin.patient-profiles.show', $patient->getKey()), ['patient_number' => 'PAT-999999'])
            ->assertStatus(405);
        $this->putJson(route('usermanagement.admin.caregiver-profiles.show', $caregiver->getKey()), ['personal_profile_id' => 999])
            ->assertStatus(405);

        $this->assertSame('Read Only Person', $profile->fresh()->full_name);
        $this->assertSame('PAT-000022', $patient->fresh()->patient_number);
        $this->assertSame($profile->getKey(), $caregiver->fresh()->personal_profile_id);
    }

    public function test_only_an_authorized_administrator_can_delete_a_phone_and_audits_safe_evidence(): void
    {
        $admin = $this->systemAdministrator();
        $profile = $this->personalProfile('Phone Owner');
        $secretPhoneValue = '+1 (555) 555-0199';
        $phone = $profile->phoneNumbers()->create(['phone_number' => $secretPhoneValue]);

        $this->actingAs($admin)
            ->deleteJson(route('usermanagement.admin.personal-profiles.phones.destroy', [$profile->getKey(), $phone->getKey()]))
            ->assertOk()
            ->assertJsonPath('deleted', true);

        $event = DB::table('audit_logs')->where('event_type', 'usermanagement.admin.profile_phone_number.deleted')->first();
        $this->assertNotNull($event);
        $this->assertSame($admin->getKey(), (int) $event->actor_id);
        $this->assertSame('profile_phone_number', $event->subject_type);
        $this->assertSame((string) $phone->getKey(), $event->subject_id);
        $this->assertNotNull($event->occurred_at);
        $this->assertSame([
            'profile_id' => $profile->getKey(),
            'outcome' => 'success',
        ], json_decode($event->metadata, true));
        $this->assertStringNotContainsString($secretPhoneValue, json_encode(DB::table('audit_logs')->get()));
        $this->assertDatabaseMissing('profile_phone_numbers', ['id' => $phone->getKey()]);
    }

    public function test_phone_deletion_is_denied_without_permission_and_cannot_target_another_profile(): void
    {
        $ordinary = User::factory()->create(['status' => 'active']);
        $profile = $this->personalProfile('Phone Owner');
        $phone = $profile->phoneNumbers()->create(['phone_number' => '+15550000111']);

        $this->actingAs($ordinary)
            ->deleteJson(route('usermanagement.admin.personal-profiles.phones.destroy', [$profile->getKey(), $phone->getKey()]))
            ->assertForbidden();
        $this->assertDatabaseHas('profile_phone_numbers', ['id' => $phone->getKey()]);

        $admin = $this->systemAdministrator();
        $differentProfile = $this->personalProfile('Another Profile');
        $this->actingAs($admin)
            ->deleteJson(route('usermanagement.admin.personal-profiles.phones.destroy', [$differentProfile->getKey(), $phone->getKey()]))
            ->assertNotFound();
        $this->assertDatabaseHas('profile_phone_numbers', ['id' => $phone->getKey()]);

        $failure = DB::table('audit_logs')->where('event_type', 'usermanagement.admin.profile_phone_number.deletion_failed')->first();
        $this->assertNotNull($failure);
        $this->assertSame('failure', json_decode($failure->metadata, true)['outcome']);
    }

    public function test_phone_deletion_remains_successful_and_does_not_log_the_phone_when_audit_fails(): void
    {
        $logPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'wp08-audit-'.bin2hex(random_bytes(8)).'.log';
        config([
            'logging.channels.wp08_test' => ['driver' => 'single', 'path' => $logPath, 'level' => 'debug'],
            'audit.operations_channel' => 'wp08_test',
        ]);
        // Provision the role before installing the failing audit fake: role
        // assignment is a separate, after-commit audited operation.
        $admin = $this->systemAdministrator();

        $this->app->instance(AuditRecorder::class, new class implements AuditRecorder
        {
            public function record(AuditEvent $event): void
            {
                throw new RuntimeException('test audit failure');
            }
        });

        $profile = $this->personalProfile('Audit Failure Owner');
        $secretPhoneValue = '+1-555-555-0177';
        $phone = $profile->phoneNumbers()->create(['phone_number' => $secretPhoneValue]);

        try {
            $this->actingAs($admin)
                ->deleteJson(route('usermanagement.admin.personal-profiles.phones.destroy', [$profile->getKey(), $phone->getKey()]))
                ->assertOk();

            $this->assertDatabaseMissing('profile_phone_numbers', ['id' => $phone->getKey()]);
            $this->assertFileExists($logPath);
            $this->assertStringNotContainsString($secretPhoneValue, (string) file_get_contents($logPath));
            $this->assertStringContainsString('usermanagement.admin.audit_event_failed', (string) file_get_contents($logPath));
        } finally {
            if (is_file($logPath)) {
                @unlink($logPath);
            }
        }
    }

    public function test_audit_history_requires_the_independent_permission_and_exposes_only_safe_bounded_fields(): void
    {
        $admin = $this->systemAdministrator();
        $sensitiveMetadataValue = 'metadata that must not be exposed';
        DB::table('audit_logs')->insert([
            'event_type' => 'usermanagement.admin.profile_phone_number.deleted',
            'category' => 'security',
            'actor_type' => 'user',
            'actor_id' => $admin->getKey(),
            'subject_type' => 'profile_phone_number',
            'subject_id' => '44',
            'attempted_identity_hmac' => null,
            'correlation_id' => (string) Str::uuid7(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'private agent',
            'metadata' => json_encode(['profile_id' => 12, 'outcome' => 'success', 'reason_code' => $sensitiveMetadataValue]),
            'occurred_at' => now('UTC')->format('Y-m-d H:i:s'),
            'retain_until' => null,
        ]);

        $response = $this->actingAs($admin)
            ->getJson(route('audit.admin.history.index', [
                'event_type' => 'usermanagement.admin.profile_phone_number.deleted',
                'resource_type' => 'profile_phone_number',
                'resource_id' => '44',
                'per_page' => 1,
            ]))
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('data.0.actor_id', $admin->getKey())
            ->assertJsonPath('data.0.metadata.profile_id', 12)
            ->assertJsonPath('data.0.metadata.outcome', 'success')
            ->assertJsonMissing(['ip_address' => '127.0.0.1'])
            ->assertJsonMissing(['user_agent' => 'private agent']);
        $this->assertStringNotContainsString($sensitiveMetadataValue, $response->getContent());

        $this->getJson(route('audit.admin.history.index', ['per_page' => 101]))->assertUnprocessable();
        $this->getJson(route('audit.admin.history.index', ['resource_type' => 'patient_profile']))->assertUnprocessable();

        $ordinary = User::factory()->create(['status' => 'active']);
        $this->actingAs($ordinary)->getJson(route('audit.admin.history.index'))->assertForbidden();

        $creator = User::factory()->create(['status' => 'active']);
        $createdProfile = $this->personalProfile('Creator owned patient');
        PatientProfile::query()->create([
            'personal_profile_id' => $createdProfile->getKey(),
            'patient_number' => 'PAT-000023',
            'created_by_user_id' => $creator->getKey(),
        ]);
        $this->actingAs($creator)->getJson(route('audit.admin.history.index'))->assertForbidden();
    }

    private function systemAdministrator(): User
    {
        $admin = User::factory()->create(['status' => 'active']);
        app(RoleAssignmentManager::class)->provisionInitialSystemAdministrator($admin);

        return $admin;
    }

    private function personalProfile(string $fullName): PersonalProfile
    {
        return PersonalProfile::query()->create([
            'user_id' => null,
            'full_name' => $fullName,
            'date_of_birth' => '1980-01-02',
            'gender' => 'female',
            'profile_completion_status' => 'complete',
            'address' => 'Example address',
        ]);
    }
}
