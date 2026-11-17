<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Data\AuditEvent;
use App\Modules\UserManagement\Application\CaregiverProfileManager;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CaregiverProfileManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_eligible_owner_can_explicitly_create_and_view_their_caregiver_profile(): void
    {
        $user = User::factory()->create();
        $personalProfile = $this->completeAccountProfile($user, ['caregiver']);

        $this->actingAs($user)
            ->get(route('usermanagement.caregiver-profile.show'))
            ->assertOk()
            ->assertSee('Create Caregiver Profile');
        $this->assertDatabaseCount('caregiver_profiles', 0);

        $this->actingAs($user)
            ->post(route('usermanagement.caregiver-profile.store'))
            ->assertRedirect(route('usermanagement.caregiver-profile.show'));

        $caregiverProfile = CaregiverProfile::query()->firstOrFail();
        $this->assertSame($personalProfile->id, $caregiverProfile->personal_profile_id);
        $this->assertSame($personalProfile->id, $caregiverProfile->personalProfile->id);
        $this->assertNotNull($caregiverProfile->created_at);
        $this->assertNotNull($caregiverProfile->updated_at);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'usermanagement.caregiver_profile.created',
            'category' => 'general',
            'actor_id' => $user->id,
            'subject_type' => 'caregiver_profile',
            'subject_id' => (string) $caregiverProfile->id,
        ]);
        $this->assertDatabaseCount('patient_profiles', 0);

        $this->actingAs($user)
            ->get(route('usermanagement.caregiver-profile.show'))
            ->assertOk()
            ->assertSee('Your Caregiver Profile is set up');
    }

    public function test_incomplete_personal_profile_is_rejected(): void
    {
        $user = User::factory()->create();
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Incomplete Caregiver',
            'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['caregiver']);

        $this->actingAs($user)
            ->postJson('/api/v1/me/caregiver-profile')
            ->assertForbidden();

        $this->assertDatabaseCount('caregiver_profiles', 0);
    }

    public function test_unauthenticated_user_cannot_create_or_view_a_caregiver_profile(): void
    {
        $this->postJson('/api/v1/me/caregiver-profile')->assertUnauthorized();
        $this->getJson('/api/v1/me/caregiver-profile')->assertUnauthorized();

        $this->assertDatabaseCount('caregiver_profiles', 0);
    }

    public function test_inactive_identity_account_cannot_create_or_view_a_caregiver_profile(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, ['caregiver']);
        $user->forceFill(['status' => 'inactive'])->save();

        $this->actingAs($user)
            ->post(route('usermanagement.caregiver-profile.store'))
            ->assertRedirect(route('identity.login'));

        $this->assertDatabaseCount('caregiver_profiles', 0);
    }

    public function test_missing_caregiver_role_is_rejected_without_creating_a_profile(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, ['patient']);

        $this->actingAs($user)
            ->postJson('/api/v1/me/caregiver-profile')
            ->assertForbidden();

        $this->assertDatabaseCount('caregiver_profiles', 0);
    }

    public function test_duplicate_create_request_returns_existing_profile_without_duplicate_or_second_audit(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, ['caregiver']);

        $this->actingAs($user)->postJson('/api/v1/me/caregiver-profile')->assertCreated()->assertJsonPath('created', true);
        $firstId = CaregiverProfile::query()->value('id');

        $this->actingAs($user)
            ->postJson('/api/v1/me/caregiver-profile')
            ->assertOk()
            ->assertJsonPath('caregiver_profile.id', $firstId)
            ->assertJsonPath('created', false);

        $this->assertDatabaseCount('caregiver_profiles', 1);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_owner_endpoint_never_exposes_another_users_caregiver_profile(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->completeAccountProfile($owner, ['caregiver']);
        $this->completeAccountProfile($other, ['caregiver']);

        $this->actingAs($owner)->postJson('/api/v1/me/caregiver-profile')->assertCreated();
        $ownerProfileId = CaregiverProfile::query()->value('id');

        $this->actingAs($other)
            ->getJson('/api/v1/me/caregiver-profile')
            ->assertOk()
            ->assertExactJson(['caregiver_profile' => null]);
        $this->actingAs($other)
            ->getJson('/api/v1/me/caregiver-profile/'.$ownerProfileId)
            ->assertNotFound();
        $this->actingAs($other)
            ->postJson('/api/v1/me/caregiver-profile')
            ->assertCreated()
            ->assertJsonPath('created', true);

        $this->assertDatabaseCount('caregiver_profiles', 2);
        $this->assertSame(1, CaregiverProfile::query()->where('personal_profile_id', $this->profileIdFor($owner))->count());
    }

    public function test_database_rejects_duplicate_personal_profile_reference(): void
    {
        $user = User::factory()->create();
        $profile = $this->completeAccountProfile($user, ['caregiver']);
        CaregiverProfile::query()->create(['personal_profile_id' => $profile->id]);

        try {
            DB::table('caregiver_profiles')->insert([
                'personal_profile_id' => $profile->id,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->fail('A Personal Profile must not have multiple Caregiver Profiles.');
        } catch (QueryException) {
            $this->assertDatabaseCount('caregiver_profiles', 1);
        }
    }

    public function test_foreign_key_rejects_missing_personal_profile(): void
    {
        try {
            DB::table('caregiver_profiles')->insert([
                'personal_profile_id' => 999999,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);
            $this->fail('Caregiver Profile must reference an existing Personal Profile.');
        } catch (QueryException) {
            $this->assertDatabaseCount('caregiver_profiles', 0);
        }
    }

    public function test_caregiver_profile_schema_has_only_approved_columns_and_non_null_timestamps(): void
    {
        $columns = collect(Schema::getColumns('caregiver_profiles'))->keyBy('name');

        $this->assertSame(['id', 'personal_profile_id', 'created_at', 'updated_at'], $columns->keys()->all());
        $this->assertFalse($columns['personal_profile_id']['nullable']);
        $this->assertFalse($columns['created_at']['nullable']);
        $this->assertFalse($columns['updated_at']['nullable']);
    }

    public function test_personal_profile_delete_is_restricted_by_caregiver_profile(): void
    {
        $user = User::factory()->create();
        $personalProfile = $this->completeAccountProfile($user, ['caregiver']);
        CaregiverProfile::query()->create(['personal_profile_id' => $personalProfile->id]);

        try {
            $personalProfile->delete();
            $this->fail('A Personal Profile referenced by a Caregiver Profile must not be hard-deleted.');
        } catch (QueryException) {
            $this->assertDatabaseHas('personal_profiles', ['id' => $personalProfile->id]);
            $this->assertDatabaseCount('caregiver_profiles', 1);
        }
    }

    public function test_audit_failure_does_not_fail_committed_caregiver_profile_creation(): void
    {
        $user = User::factory()->create();
        $this->completeAccountProfile($user, ['caregiver']);
        $this->app->instance(AuditRecorder::class, new class implements AuditRecorder
        {
            public function record(AuditEvent $event): void
            {
                throw new RuntimeException('simulated audit outage');
            }
        });

        $this->actingAs($user)
            ->postJson('/api/v1/me/caregiver-profile')
            ->assertCreated();

        $this->assertDatabaseCount('caregiver_profiles', 1);
    }

    public function test_wp06_can_check_caregiver_profile_through_the_public_contract(): void
    {
        $user = User::factory()->create();
        $profile = $this->completeAccountProfile($user, ['caregiver']);
        $manager = app(CaregiverProfileManager::class);

        $this->assertFalse($manager->existsForPersonalProfile((int) $profile->id));
        $manager->createForOwner((int) $user->id);
        $this->assertTrue($manager->existsForPersonalProfile((int) $profile->id));
    }

    public function test_wp06_consumes_the_public_caregiver_contract_without_private_table_access(): void
    {
        $source = (string) file_get_contents(app_path('Modules/UserManagement/Application/PatientProfileManager.php'));

        $this->assertStringContainsString('CaregiverProfileAvailabilityContract', $source);
        $this->assertDoesNotMatchRegularExpression('/DB::table\s*\(\s*[\'"]caregiver_profiles[\'"]/', $source);
        $this->assertDoesNotMatchRegularExpression('/Schema::hasTable\s*\(\s*[\'"]caregiver_profiles[\'"]/', $source);
    }

    public function test_role_eligibility_check_and_insert_share_a_transaction(): void
    {
        $user = User::factory()->create();
        $profile = $this->completeAccountProfile($user, ['caregiver']);
        $transactionLevelBeforeRequest = DB::transactionLevel();
        $contract = Mockery::mock(InitialRoleSelectionContract::class);
        $contract->shouldReceive('isEligibleForRoleProfile')
            ->once()
            ->with((int) $profile->id, 'caregiver')
            ->andReturnUsing(function () use ($transactionLevelBeforeRequest): bool {
                $this->assertGreaterThan($transactionLevelBeforeRequest, DB::transactionLevel());

                return true;
            });
        $contract->shouldNotReceive('replaceForProfile');
        $this->app->instance(InitialRoleSelectionContract::class, $contract);

        app(CaregiverProfileManager::class)->createForOwner((int) $user->id);

        $this->assertDatabaseCount('caregiver_profiles', 1);
    }

    /** @param list<string> $roles */
    private function completeAccountProfile(User $user, array $roles): PersonalProfile
    {
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Test Caregiver',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);
        $contract = app(InitialRoleSelectionContract::class);
        $contract->replaceForProfile((int) $profile->id, $roles);

        DB::transaction(function () use ($profile, $contract): void {
            $locked = PersonalProfile::query()->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $this->assertTrue($contract->hasValidInitialSelectionForCompletion((int) $locked->id));
            $locked->profile_completion_status = 'complete';
            $locked->save();
        });

        return $profile->fresh();
    }

    private function profileIdFor(User $user): int
    {
        return (int) PersonalProfile::query()->where('user_id', $user->id)->value('id');
    }
}
