<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\Audit\Contracts\AuditRecorder;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\ProfilePhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class PersonalProfileManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_view_only_their_own_profile(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $profile = $this->profileFor($owner, ['full_name' => 'Owner Name']);

        $this->actingAs($owner)
            ->get(route('usermanagement.profile.show'))
            ->assertOk()
            ->assertSee('Owner Name');

        $this->actingAs($other)
            ->get(route('usermanagement.profile.show'))
            ->assertNotFound();

        $this->assertSame($owner->getKey(), $profile->fresh()->user_id);
    }

    public function test_profile_update_validates_fields_completes_with_wp05_contract_and_audits_basic_facts(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user);

        $this->actingAs($user)
            ->put(route('usermanagement.profile.update'), [
                'full_name' => str_repeat('A', 255),
                'date_of_birth' => '1990-05-10',
                'gender' => 'female',
                'address' => 'Riyadh',
                'roles' => ['patient'],
            ])
            ->assertRedirect(route('usermanagement.profile.show'));

        $this->assertSame('complete', $profile->fresh()->profile_completion_status);
        $this->assertSame(str_repeat('A', 255), $profile->fresh()->full_name);
        $this->assertDatabaseHas('personal_profile_role_selections', [
            'personal_profile_id' => $profile->id,
            'role' => 'patient',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event_type' => 'usermanagement.personal_profile.completed',
            'category' => 'general',
            'actor_type' => 'user',
            'actor_id' => $user->id,
            'subject_type' => 'personal_profile',
            'subject_id' => (string) $profile->id,
        ]);
    }

    public function test_missing_required_information_and_missing_selection_keep_profile_incomplete(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user);

        $this->actingAs($user)
            ->put(route('usermanagement.profile.update'), [
                'full_name' => 'New Name',
                'date_of_birth' => '1990-05-10',
                'gender' => 'male',
            ])
            ->assertRedirect(route('usermanagement.profile.completion.show'));

        $this->assertSame('incomplete', $profile->fresh()->profile_completion_status);

        $this->actingAs($user)
            ->put(route('usermanagement.profile.update'), [
                'full_name' => null,
                'date_of_birth' => '1990-05-10',
                'gender' => 'male',
                'roles' => ['patient'],
            ])
            ->assertRedirect(route('usermanagement.profile.completion.show'));

        $this->assertSame('incomplete', $profile->fresh()->profile_completion_status);
    }

    public function test_role_selection_contract_failure_rolls_back_fields_and_does_not_claim_completion(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user);
        $contract = \Mockery::mock(InitialRoleSelectionContract::class);
        $transactionLevelBeforeRequest = DB::transactionLevel();
        $contract->shouldReceive('replaceForProfile')->never();
        $contract->shouldReceive('hasValidInitialSelectionForCompletion')
            ->once()
            ->with((int) $profile->id)
            ->andReturnUsing(function () use ($transactionLevelBeforeRequest): never {
                $this->assertSame($transactionLevelBeforeRequest + 1, DB::transactionLevel());
                throw new RuntimeException('database details must not reach the response');
            });
        $contract->shouldReceive('isEligibleForRoleProfile')->never();
        $this->app->instance(InitialRoleSelectionContract::class, $contract);

        $this->actingAs($user)
            ->withHeader('Accept', 'application/json')
            ->putJson('/api/v1/me/profile', [
                'full_name' => 'Should Roll Back',
                'date_of_birth' => '1990-05-10',
                'gender' => 'female',
            ])
            ->assertStatus(503)
            ->assertJsonPath('error', 'PROFILE_COMPLETION_UNAVAILABLE');

        $this->assertNull($profile->fresh()->full_name);
        $this->assertSame('incomplete', $profile->fresh()->profile_completion_status);
    }

    public function test_completed_profile_rejects_role_changes_and_required_field_clear_regresses_completion(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user, [
            'full_name' => 'Complete Name',
            'date_of_birth' => '1990-05-10',
            'gender' => 'female',
            'profile_completion_status' => 'incomplete',
        ]);

        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['patient']);
        $this->actingAs($user)->put(route('usermanagement.profile.update'), [
            'full_name' => 'Complete Name',
            'date_of_birth' => '1990-05-10',
            'gender' => 'female',
        ])->assertRedirect(route('usermanagement.profile.show'));
        $this->assertSame('complete', $profile->fresh()->profile_completion_status);

        $this->actingAs($user)->put(route('usermanagement.profile.update'), [
            'roles' => ['caregiver'],
        ])->assertSessionHasErrors('roles');
        $this->assertSame(['patient'], $profile->fresh()->roleSelections()->pluck('role')->all());

        $this->actingAs($user)->put(route('usermanagement.profile.update'), [
            'full_name' => null,
        ])->assertRedirect(route('usermanagement.profile.completion.show'));
        $this->assertSame('incomplete', $profile->fresh()->profile_completion_status);

        $this->actingAs($user)->put(route('usermanagement.profile.update'), [
            'roles' => ['caregiver'],
        ])->assertSessionHasErrors('roles');
        $this->assertSame(['patient'], $profile->fresh()->roleSelections()->pluck('role')->all());
    }

    public function test_role_selection_remains_locked_after_completion_regresses_through_the_api(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, ['patient']);

        $this->actingAs($user)
            ->putJson('/api/v1/me/profile', [
                'full_name' => 'API Complete User',
                'date_of_birth' => '1990-05-10',
                'gender' => 'female',
            ])
            ->assertOk()
            ->assertJsonPath('profile.profile_completion_status', 'complete');

        $this->putJson('/api/v1/me/profile', ['full_name' => null])
            ->assertOk()
            ->assertJsonPath('profile.profile_completion_status', 'incomplete');

        $this->putJson('/api/v1/me/profile', ['roles' => ['caregiver']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('roles');
        $this->assertSame(['patient'], $profile->fresh()->roleSelections()->pluck('role')->all());
    }

    public function test_phone_numbers_can_be_added_viewed_updated_and_deleted_with_duplicate_protection(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $profile = $this->profileFor($user, ['profile_completion_status' => 'complete']);
        $otherProfile = $this->profileFor($other, ['profile_completion_status' => 'complete']);

        $this->actingAs($user)->post(route('usermanagement.profile.phones.store'), [
            'phone_number' => '+966500000001',
        ])->assertRedirect();

        $phone = $profile->phoneNumbers()->firstOrFail();
        $this->actingAs($user)->get(route('usermanagement.profile.show'))->assertSee('+966500000001');
        $this->actingAs($user)->put(route('usermanagement.profile.phones.update', ['phoneNumber' => $phone->id]), [
            'phone_number' => '+966500000002',
        ])->assertRedirect();

        $this->actingAs($user)->post(route('usermanagement.profile.phones.store'), [
            'phone_number' => '+966500000002',
        ])->assertSessionHasErrors('phone_number');

        $otherProfile->phoneNumbers()->create(['phone_number' => '+966500000002']);
        $this->actingAs($user)->delete(route('usermanagement.profile.phones.destroy', ['phoneNumber' => $phone->id]))
            ->assertRedirect();
        $this->assertDatabaseMissing('profile_phone_numbers', ['id' => $phone->id]);

        $this->actingAs($user)->delete(route('usermanagement.profile.phones.destroy', ['phoneNumber' => $otherProfile->phoneNumbers()->firstOrFail()->id]))
            ->assertNotFound();

        $this->assertSame([
            'usermanagement.profile_phone_number.added',
            'usermanagement.profile_phone_number.updated',
            'usermanagement.profile_phone_number.deleted',
        ], AuditLog::query()->where('actor_id', $user->id)->orderBy('id')->pluck('event_type')->all());
        $this->assertSame(3, AuditLog::query()->where('actor_id', $user->id)->where('category', 'general')->count());
    }

    public function test_api_profile_contract_returns_owned_profile_and_phone_numbers(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user, ['full_name' => 'API Owner', 'profile_completion_status' => 'incomplete']);
        $profile->phoneNumbers()->create(['phone_number' => '+966500000010']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/me/profile')
            ->assertOk()
            ->assertJsonPath('profile.full_name', 'API Owner')
            ->assertJsonPath('profile.phone_numbers.0.phone_number', '+966500000010');
    }

    public function test_incomplete_profile_gate_redirects_web_and_returns_api_error_code(): void
    {
        $this->withoutVite();
        $user = User::factory()->create();
        $this->profileFor($user);

        Route::middleware(['web', 'auth', 'account.active', 'profile.complete'])
            ->get('/__wp04/web-restricted', static fn () => response('restricted'))
            ->name('test.wp04.web-restricted');
        Route::middleware(['api', 'auth:sanctum', 'account.active', 'profile.complete'])
            ->get('/api/v1/__wp04/restricted', static fn () => response()->json(['restricted' => true]))
            ->name('test.wp04.api-restricted');

        $this->actingAs($user)
            ->get('/__wp04/web-restricted')
            ->assertRedirect(route('usermanagement.profile.completion.show'));

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/__wp04/restricted')
            ->assertForbidden()
            ->assertJsonPath('error', 'PROFILE_INCOMPLETE');

        $this->actingAs($user)
            ->get(route('usermanagement.profile.completion.show'))
            ->assertOk();
    }

    public function test_audit_failure_does_not_fail_a_committed_profile_update(): void
    {
        $user = User::factory()->create();
        $profile = $this->profileFor($user);
        $this->app->instance(AuditRecorder::class, new class implements AuditRecorder
        {
            public function record(\App\Modules\Audit\Data\AuditEvent $event): void
            {
                throw new RuntimeException('audit storage unavailable');
            }
        });

        $this->actingAs($user)
            ->put(route('usermanagement.profile.update'), ['address' => 'Updated address'])
            ->assertRedirect(route('usermanagement.profile.completion.show'));

        $this->assertSame('Updated address', $profile->fresh()->address);
    }

    private function profileFor(User $user, array $attributes = []): PersonalProfile
    {
        return PersonalProfile::query()->create([
            'user_id' => $user->getKey(),
            ...$attributes,
        ]);
    }
}
