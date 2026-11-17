<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\UserManagement\Models\PersonalProfile;
use App\Modules\UserManagement\Models\ProfilePhoneNumber;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PersonalProfilePersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_wp02_and_later_schema_is_preserved_with_the_user_management_role_lock_marker(): void
    {
        $this->assertTrue(Schema::hasTable('personal_profiles'));
        $this->assertTrue(Schema::hasTable('profile_phone_numbers'));
        $this->assertTrue(Schema::hasTable('personal_profile_role_selections'));

        $this->assertTrue(Schema::hasTable('patient_number_counters'));
        $this->assertTrue(Schema::hasTable('patient_profiles'));
        $this->assertTrue(Schema::hasTable('caregiver_profiles'));

        $profileColumns = collect(Schema::getColumns('personal_profiles'))->keyBy('name');
        $this->assertSame([
            'id',
            'user_id',
            'full_name',
            'date_of_birth',
            'gender',
            'profile_completion_status',
            'address',
            'created_at',
            'updated_at',
            'role_selection_locked_at',
        ], $profileColumns->keys()->all());
        $this->assertTrue($profileColumns['user_id']['nullable']);
        $this->assertTrue($profileColumns['full_name']['nullable']);
        $this->assertTrue($profileColumns['date_of_birth']['nullable']);
        $this->assertTrue($profileColumns['gender']['nullable']);
        $this->assertTrue($profileColumns['address']['nullable']);
        $this->assertFalse($profileColumns['profile_completion_status']['nullable']);
        $this->assertFalse($profileColumns['created_at']['nullable']);
        $this->assertFalse($profileColumns['updated_at']['nullable']);
        $this->assertTrue($profileColumns['role_selection_locked_at']['nullable']);

        $phoneColumns = collect(Schema::getColumns('profile_phone_numbers'))->keyBy('name');
        $this->assertSame([
            'id',
            'personal_profile_id',
            'phone_number',
            'created_at',
            'updated_at',
        ], $phoneColumns->keys()->all());
        $this->assertSame('varchar', strtolower($phoneColumns['phone_number']['type']));
        $this->assertFalse($phoneColumns['phone_number']['nullable']);
        $this->assertFalse($phoneColumns['created_at']['nullable']);
        $this->assertFalse($phoneColumns['updated_at']['nullable']);
    }

    public function test_accountless_profiles_are_allowed_and_default_to_incomplete(): void
    {
        $first = PersonalProfile::query()->create([]);
        $second = PersonalProfile::query()->create([]);
        $first->refresh();

        $this->assertNull($first->user_id);
        $this->assertSame('incomplete', $first->profile_completion_status);
        $this->assertNotNull($first->created_at);
        $this->assertNotNull($first->updated_at);
        $this->assertSame(2, PersonalProfile::query()->count());
        $this->assertNotSame($first->getKey(), $second->getKey());
    }

    public function test_one_account_cannot_be_linked_to_multiple_personal_profiles(): void
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create(['user_id' => $user->getKey()]);

        $this->expectException(QueryException::class);
        PersonalProfile::query()->create(['user_id' => $user->getKey()]);
    }

    public function test_invalid_user_foreign_key_is_rejected(): void
    {
        $this->expectException(QueryException::class);
        PersonalProfile::query()->create(['user_id' => 9223372036854770000]);
    }

    public function test_invalid_personal_profile_foreign_key_is_rejected_for_phone_numbers(): void
    {
        $this->expectException(QueryException::class);
        ProfilePhoneNumber::query()->create([
            'personal_profile_id' => 9223372036854770000,
            'phone_number' => '+966500000001',
        ]);
    }

    public function test_phone_numbers_allow_multiple_per_profile_and_duplicates_across_profiles(): void
    {
        $first = PersonalProfile::query()->create([]);
        $second = PersonalProfile::query()->create([]);

        $first->phoneNumbers()->createMany([
            ['phone_number' => '+966500000001'],
            ['phone_number' => '+966500000002'],
        ]);
        $second->phoneNumbers()->create(['phone_number' => '+966500000001']);

        $this->assertCount(2, $first->phoneNumbers);
        $this->assertCount(1, $second->phoneNumbers);
    }

    public function test_duplicate_phone_number_within_one_profile_is_rejected(): void
    {
        $profile = PersonalProfile::query()->create([]);
        $profile->phoneNumbers()->create(['phone_number' => '+966500000001']);

        $this->expectException(QueryException::class);
        $profile->phoneNumbers()->create(['phone_number' => '+966500000001']);
    }

    public function test_profile_with_phone_records_cannot_be_deleted_by_cascade(): void
    {
        $profile = PersonalProfile::query()->create([]);
        $profile->phoneNumbers()->create(['phone_number' => '+966500000001']);

        $this->expectException(QueryException::class);
        $profile->delete();
    }

    public function test_user_with_a_personal_profile_cannot_be_deleted_by_cascade(): void
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create(['user_id' => $user->getKey()]);

        $this->expectException(QueryException::class);
        $user->delete();
    }
}
