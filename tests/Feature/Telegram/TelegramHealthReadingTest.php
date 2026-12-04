<?php

namespace Tests\Feature\Telegram;

use App\Models\User;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\HealthData\Models\BloodGlucoseReading;
use App\Modules\HealthData\Models\BloodPressureReading;
use App\Modules\Telegram\Models\TelegramUpdateReceipt;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TelegramHealthReadingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'synthetic-health-webhook-secret';

    private int $updateId = 7000;

    private int $telegramId = 9700;

    private bool $failTelegramMessages = false;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.bot_token' => 'synthetic-health-bot-token',
            'cache.default' => 'array',
        ]);
        Cache::store('array')->flush();
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            if ($this->failTelegramMessages && str_ends_with($request->url(), '/sendMessage')) {
                return Http::response(['ok' => false], 500);
            }

            return Http::response(['ok' => true]);
        });
    }

    public function test_complete_pressure_flow_records_through_manager_with_selected_patient_and_aden_timestamp(): void
    {
        [$user, $patientId, $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, '120')->assertOk();
        $this->message($telegramId, '80')->assertOk();
        $this->message($telegramId, '75')->assertOk();

        $reading = BloodPressureReading::query()->firstOrFail();
        $this->assertSame($patientId, (int) $reading->patient_id);
        $this->assertSame((int) $user->id, (int) $reading->recorded_by);
        $this->assertSame(120, (int) $reading->systolic);
        $this->assertSame(80, (int) $reading->diastolic);
        $this->assertSame(75, (int) $reading->pulse);
        $this->assertSame('mmHg', $reading->unit);
        $this->assertSame('Asia/Aden', $reading->measured_at_timezone);
        $this->assertSame('resolved', $reading->timestamp_status);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم تسجيل ضغط الدم بنجاح')
            && isset($request['reply_markup']['inline_keyboard']));
    }

    public function test_invalid_systolic_value_is_rejected_and_flow_can_continue(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, '0')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الضغط الانقباضي'));
        $this->message($telegramId, '120')->assertOk();
        $this->message($telegramId, '80')->assertOk();
        $this->sendCallback($telegramId, 'reading_skip')->assertOk();
        $this->assertSame(1, BloodPressureReading::query()->count());
    }

    public function test_invalid_diastolic_value_is_rejected_without_advancing(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, '120')->assertOk();
        $this->message($telegramId, '65536')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        $this->message($telegramId, '80')->assertOk();
        $this->sendCallback($telegramId, 'reading_skip')->assertOk();
        $this->assertSame(80, (int) BloodPressureReading::query()->firstOrFail()->diastolic);
    }

    public function test_pressure_pulse_can_be_skipped(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, '120')->assertOk();
        $this->message($telegramId, '80')->assertOk();
        $this->sendCallback($telegramId, 'reading_skip')->assertOk();
        $this->assertNull(BloodPressureReading::query()->firstOrFail()->pulse);
    }

    public function test_invalid_pulse_is_rejected_and_valid_pulse_can_be_submitted(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, '120')->assertOk();
        $this->message($telegramId, '80')->assertOk();
        $this->message($telegramId, '0')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        $this->message($telegramId, '75')->assertOk();
        $this->assertSame(75, (int) BloodPressureReading::query()->firstOrFail()->pulse);
    }

    public function test_glucose_can_be_recorded_in_mg_dl_with_selected_context(): void
    {
        [, $patientId, $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '120.250')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:mg/dL')->assertOk();
        $this->sendCallback($telegramId, 'reading_context:fasting')->assertOk();

        $reading = BloodGlucoseReading::query()->firstOrFail();
        $this->assertSame($patientId, (int) $reading->patient_id);
        $this->assertSame('120.250', $reading->value);
        $this->assertSame('mg/dL', $reading->unit);
        $this->assertSame('fasting', $reading->context);
        $this->assertSame('Asia/Aden', $reading->measured_at_timezone);
    }

    public function test_glucose_can_be_recorded_in_mmol_l_without_rounding(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '5.275')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:mmol/L')->assertOk();
        $this->sendCallback($telegramId, 'reading_context:random')->assertOk();

        $reading = BloodGlucoseReading::query()->firstOrFail();
        $this->assertSame('5.275', $reading->value);
        $this->assertSame('mmol/L', $reading->unit);
        $this->assertSame('random', $reading->context);
    }

    public function test_invalid_glucose_value_is_rejected_and_flow_remains_at_value_step(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '0')->assertOk();
        $this->message($telegramId, '1.2345')->assertOk();
        $this->assertSame(0, BloodGlucoseReading::query()->count());
        $this->message($telegramId, '5.275')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:mg/dL')->assertOk();
        $this->sendCallback($telegramId, 'reading_context:unspecified')->assertOk();
        $this->assertSame('5.275', BloodGlucoseReading::query()->firstOrFail()->value);
    }

    public function test_invalid_glucose_unit_is_rejected_and_valid_unit_can_follow(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '100')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:invalid')->assertOk();
        $this->assertSame(0, BloodGlucoseReading::query()->count());
        $this->sendCallback($telegramId, 'reading_glucose_unit:mg/dL')->assertOk();
        $this->sendCallback($telegramId, 'reading_context:after_meal')->assertOk();
        $reading = BloodGlucoseReading::query()->firstOrFail();
        $this->assertSame('mg/dL', $reading->unit);
        $this->assertSame('after_meal', $reading->context);
    }

    public function test_glucose_context_can_be_skipped_to_unspecified(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '100')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:mmol/L')->assertOk();
        $this->sendCallback($telegramId, 'reading_skip')->assertOk();
        $this->assertSame('unspecified', BloodGlucoseReading::query()->firstOrFail()->context);
    }

    public function test_unlinked_account_cannot_start_recording(): void
    {
        $this->sendCallback(9799, 'bp')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'ربط حسابك'));
    }

    public function test_missing_selected_patient_directs_user_to_selection(): void
    {
        [$user, , $telegramId] = $this->linkedOwner(false);
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, '120')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'اختر ملف المريض أولاً')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'patients');
        $this->assertDatabaseHas('telegram_accounts', ['user_id' => $user->id, 'selected_patient_profile_id' => null]);
    }

    public function test_caregiver_without_health_data_record_permission_cannot_write(): void
    {
        [$caregiver, $patientId, $telegramId] = $this->linkedCaregiver([PermissionGroup::HealthDataView]);
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->assertSame(0, BloodGlucoseReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لا تملك صلاحية تسجيل'));
        $this->assertDatabaseHas('telegram_accounts', ['user_id' => $caregiver->id, 'selected_patient_profile_id' => $patientId]);
    }

    public function test_inaccessible_selected_patient_is_cleared_and_rejected(): void
    {
        [$user, , $telegramId] = $this->linkedOwner();
        [, $foreignPatientId] = $this->newPatientOwner();
        DB::table('telegram_accounts')->where('user_id', $user->id)->update(['selected_patient_profile_id' => $foreignPatientId]);

        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        $this->assertNull(DB::table('telegram_accounts')->where('user_id', $user->id)->value('selected_patient_profile_id'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لم يعد بإمكانك الوصول'));
    }

    public function test_active_recording_can_be_canceled(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->message($telegramId, 'إلغاء')->assertOk();
        $this->message($telegramId, '120')->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, DB::table('telegram_update_receipts')->orderByDesc('update_id')->value('status'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم إلغاء تسجيل القراءة'));
    }

    public function test_main_menu_callback_returns_from_active_conversation_and_clears_it(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->sendCallback($telegramId, 'main_menu')->assertOk();
        $this->message($telegramId, '120')->assertOk();

        $this->assertSame(0, BloodPressureReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['text'] === 'القائمة الرئيسية:'
            && count($request['reply_markup']['inline_keyboard']) === 2);
    }

    public function test_back_to_workspace_clears_active_reading_state(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->sendCallback($telegramId, 'workspace')->assertOk();
        $this->message($telegramId, '120')->assertOk();

        $this->assertSame(0, BloodPressureReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الملف المحدد حالياً'));
    }

    public function test_expired_conversation_returns_clear_message_and_can_restart(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->travel(16)->minutes();

        $this->message($telegramId, '120')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'انتهت جلسة تسجيل القراءة')
            && count($request['reply_markup']['inline_keyboard']) === 4);

        $this->sendCallback($telegramId, 'bp')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'أدخل ضغط الدم الانقباضي'));
    }

    public function test_repeated_successful_update_does_not_record_a_second_reading(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '5.275')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:mmol/L')->assertOk();
        $update = $this->callbackUpdate($telegramId, 'reading_context:fasting');
        $this->webhook($update)->assertOk();
        $sentCount = Http::recorded()->count();
        $this->webhook($update)->assertOk();

        $this->assertSame(1, BloodGlucoseReading::query()->count());
        $this->assertSame($sentCount, Http::recorded()->count());
    }

    public function test_failed_step_prompt_replay_does_not_consume_the_same_message_twice(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $update = $this->messageUpdate($telegramId, '120');
        $this->failTelegramMessages = true;
        $this->webhook($update)->assertServiceUnavailable();

        $this->failTelegramMessages = false;
        $this->webhook($update)->assertOk();
        $this->assertSame(0, BloodPressureReading::query()->count());
        $this->message($telegramId, '80')->assertOk();
        $this->sendCallback($telegramId, 'reading_skip')->assertOk();
        $reading = BloodPressureReading::query()->firstOrFail();
        $this->assertSame(120, (int) $reading->systolic);
        $this->assertSame(80, (int) $reading->diastolic);
    }

    public function test_failed_success_confirmation_replay_does_not_record_glucose_twice(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'glucose')->assertOk();
        $this->message($telegramId, '5.275')->assertOk();
        $this->sendCallback($telegramId, 'reading_glucose_unit:mmol/L')->assertOk();
        $update = $this->callbackUpdate($telegramId, 'reading_context:fasting');
        $this->failTelegramMessages = true;
        $this->webhook($update)->assertServiceUnavailable();
        $this->assertSame(1, BloodGlucoseReading::query()->count());

        $this->failTelegramMessages = false;
        $this->webhook($update)->assertOk();
        $this->assertSame(1, BloodGlucoseReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم تسجيل قراءة السكر بنجاح'));
    }

    private function linkedOwner(bool $selected = true): array
    {
        [$user, $patientId] = $this->newPatientOwner();
        $telegramId = $this->nextTelegramId();
        $this->link($user, $telegramId, $selected ? $patientId : null);

        return [$user, $patientId, $telegramId];
    }

    private function linkedCaregiver(array $permissions): array
    {
        $caregiver = User::factory()->create();
        $caregiverProfile = PersonalProfile::query()->create([
            'user_id' => $caregiver->id, 'full_name' => 'Synthetic caregiver',
            'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $caregiverProfile->id, ['caregiver']);
        $caregiverProfile->forceFill([
            'date_of_birth' => '1990-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete',
        ])->save();
        CaregiverProfile::query()->create(['personal_profile_id' => $caregiverProfile->id]);
        [, $patientId] = $this->newPatientOwner();
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patientId, 'caregiver_user_id' => $caregiver->id,
            'status' => 'ACTIVE', 'activated_at' => now(),
        ]);
        foreach ($permissions as $permission) {
            CareRelationshipPermission::query()->create([
                'care_relationship_id' => $relationship->id,
                'permission_group' => $permission->value,
            ]);
        }
        $telegramId = $this->nextTelegramId();
        $this->link($caregiver, $telegramId, $patientId);

        return [$caregiver, $patientId, $telegramId];
    }

    private function newPatientOwner(): array
    {
        $user = User::factory()->create();
        $personal = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => 'Synthetic patient',
            'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $personal->id, ['patient', 'caregiver']);
        $personal->forceFill([
            'date_of_birth' => '1990-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete',
        ])->save();
        CaregiverProfile::query()->create(['personal_profile_id' => $personal->id]);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $personal->id,
            'patient_number' => 'T'.str_pad((string) (PatientProfile::query()->count() + 1), 7, '0', STR_PAD_LEFT),
            'created_by_user_id' => $user->id,
        ]);

        return [$user, (int) $patient->id];
    }

    private function link(User $user, int $telegramId, ?int $patientId): void
    {
        DB::table('telegram_accounts')->insert([
            'user_id' => $user->id, 'telegram_id' => $telegramId,
            'selected_patient_profile_id' => $patientId, 'linked_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function sendCallback(int $telegramId, string $data)
    {
        return $this->webhook($this->callbackUpdate($telegramId, $data));
    }

    private function message(int $telegramId, string $text)
    {
        return $this->webhook([
            ...$this->messageUpdate($telegramId, $text),
        ]);
    }

    private function callbackUpdate(int $telegramId, string $data): array
    {
        $id = $this->updateId++;

        return [
            'update_id' => $id,
            'callback_query' => [
                'id' => 'synthetic-callback-'.$id,
                'from' => ['id' => $telegramId],
                'data' => $data,
                'message' => ['chat' => ['id' => $telegramId, 'type' => 'private']],
            ],
        ];
    }

    private function messageUpdate(int $telegramId, string $text): array
    {
        return [
            'update_id' => $this->updateId++,
            'message' => [
                'from' => ['id' => $telegramId],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'text' => $text,
            ],
        ];
    }

    private function webhook(array $update)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::SECRET)
            ->postJson('/api/v1/telegram/webhook', $update);
    }

    private function nextTelegramId(): int
    {
        return $this->telegramId++;
    }
}
