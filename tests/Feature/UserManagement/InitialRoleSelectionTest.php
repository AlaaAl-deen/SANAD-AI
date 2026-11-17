<?php

namespace Tests\Feature\UserManagement;

use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\PersonalProfileRoleSelection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class InitialRoleSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp05_schema_has_only_the_approved_role_selection_fields_and_constraints(): void
    {
        $this->assertSame([
            'id',
            'personal_profile_id',
            'role',
            'created_at',
            'updated_at',
        ], array_column(Schema::getColumns('personal_profile_role_selections'), 'name'));

        $indexes = Schema::getIndexes('personal_profile_role_selections');
        $this->assertTrue(collect($indexes)->contains(static fn (array $index): bool =>
            $index['unique']
            && $index['columns'] === ['personal_profile_id', 'role']
        ));

        $foreignKeys = Schema::getForeignKeys('personal_profile_role_selections');
        $this->assertTrue(collect($foreignKeys)->contains(static fn (array $foreignKey): bool =>
            $foreignKey['columns'] === ['personal_profile_id']
            && $foreignKey['foreign_table'] === 'personal_profiles'
            && $foreignKey['foreign_columns'] === ['id']
        ));
    }

    public function test_patient_only_caregiver_only_and_both_roles_are_persisted(): void
    {
        $manager = app(InitialRoleSelectionContract::class);
        $patientProfile = $this->profile();
        $caregiverProfile = $this->profile();
        $bothProfile = $this->profile();

        $this->assertSame(['patient'], $manager->replaceForProfile((int) $patientProfile->id, ['patient']));
        $this->assertSame(['caregiver'], $manager->replaceForProfile((int) $caregiverProfile->id, ['caregiver']));
        $this->assertSame(['caregiver', 'patient'], $manager->replaceForProfile((int) $bothProfile->id, ['patient', 'caregiver']));

        $this->assertDatabaseHas('personal_profile_role_selections', [
            'personal_profile_id' => $patientProfile->id,
            'role' => 'patient',
        ]);
        $this->assertDatabaseHas('personal_profile_role_selections', [
            'personal_profile_id' => $caregiverProfile->id,
            'role' => 'caregiver',
        ]);
        $this->assertSame(['caregiver', 'patient'], $bothProfile->roleSelections()->orderBy('role')->pluck('role')->all());
    }

    public function test_empty_unsupported_and_duplicate_role_sets_are_rejected(): void
    {
        $manager = app(InitialRoleSelectionContract::class);
        $profile = $this->profile();

        foreach ([[], ['patient', 'unsupported'], ['patient', 'patient']] as $roles) {
            try {
                $manager->replaceForProfile((int) $profile->id, $roles);
                $this->fail('Expected invalid role selection to be rejected.');
            } catch (ValidationException) {
                $this->assertSame(0, PersonalProfileRoleSelection::query()->count());
            }
        }
    }

    public function test_selections_can_be_replaced_idempotently_while_profile_is_incomplete(): void
    {
        $manager = app(InitialRoleSelectionContract::class);
        $profile = $this->profile();

        $manager->replaceForProfile((int) $profile->id, ['patient']);
        $this->assertSame(['caregiver'], $manager->replaceForProfile((int) $profile->id, ['caregiver']));
        $this->assertSame(['caregiver'], $profile->fresh()->roleSelections()->pluck('role')->all());

        $caregiverSelection = $profile->fresh()->roleSelections()->firstOrFail();
        $manager->replaceForProfile((int) $profile->id, ['caregiver']);
        $sameSelection = $profile->fresh()->roleSelections()->firstOrFail();
        $this->assertSame($caregiverSelection->id, $sameSelection->id);
        $this->assertSame($caregiverSelection->created_at, $sameSelection->created_at);
    }

    public function test_profile_completion_prevents_selection_changes(): void
    {
        $manager = app(InitialRoleSelectionContract::class);
        $profile = $this->profile('complete');

        try {
            $manager->replaceForProfile((int) $profile->id, ['patient']);
            $this->fail('A completed profile must not accept role changes.');
        } catch (ValidationException) {
            $this->assertSame(0, $profile->roleSelections()->count());
        }
    }

    public function test_missing_profile_is_reported_as_not_found(): void
    {
        $this->expectException(ModelNotFoundException::class);

        app(InitialRoleSelectionContract::class)->replaceForProfile(9_876_543_210, ['patient']);
    }

    public function test_completion_eligibility_uses_valid_saved_selections(): void
    {
        $contract = app(InitialRoleSelectionContract::class);
        $profile = $this->profile();

        $this->assertFalse(DB::transaction(fn (): bool => $contract->hasValidInitialSelectionForCompletion((int) $profile->id)));
        $contract->replaceForProfile((int) $profile->id, ['patient']);
        $this->assertTrue(DB::transaction(fn (): bool => $contract->hasValidInitialSelectionForCompletion((int) $profile->id)));
    }

    public function test_role_profile_eligibility_requires_completed_profile_and_selected_role(): void
    {
        $contract = app(InitialRoleSelectionContract::class);
        $incomplete = $this->profile();
        $completed = $this->profile();
        $contract->replaceForProfile((int) $incomplete->id, ['patient']);
        $contract->replaceForProfile((int) $completed->id, ['patient', 'caregiver']);
        $completed->profile_completion_status = 'complete';
        $completed->save();

        $this->assertFalse(DB::transaction(fn (): bool => $contract->isEligibleForRoleProfile((int) $incomplete->id, 'patient')));
        $this->assertFalse(DB::transaction(fn (): bool => $contract->isEligibleForRoleProfile((int) $completed->id, 'unknown')));
        $this->assertTrue(DB::transaction(fn (): bool => $contract->isEligibleForRoleProfile((int) $completed->id, 'caregiver')));
    }

    public function test_database_unique_constraint_rejects_duplicate_profile_role_pairs(): void
    {
        $profile = $this->profile();
        $now = now('UTC');
        $values = [
            'personal_profile_id' => $profile->id,
            'role' => 'patient',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        DB::table('personal_profile_role_selections')->insert($values);

        $this->expectException(QueryException::class);
        DB::table('personal_profile_role_selections')->insert($values);
    }

    private function profile(string $status = 'incomplete'): PersonalProfile
    {
        return PersonalProfile::query()->create([
            'profile_completion_status' => $status,
        ]);
    }
}
