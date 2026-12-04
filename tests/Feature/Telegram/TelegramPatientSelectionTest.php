<?php

namespace Tests\Feature\Telegram;

use App\Models\User;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\Telegram\Application\TelegramPatientSelectionService;
use App\Modules\Telegram\Application\TelegramAccountLinkingService;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\AuthorizedRepresentativeAssignment;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TelegramPatientSelectionTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'synthetic-selection-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.webhook_secret' => self::SECRET, 'services.telegram.bot_token' => 'synthetic-selection-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
    }

    public function test_unlinked_telegram_id_cannot_view_or_select_profiles(): void
    {
        $this->sendCallback(3001, 9301, 'patients')->assertOk();
        $this->assertDatabaseCount('telegram_accounts', 0);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'ربط حسابك'));
    }

    public function test_single_eligible_profile_is_automatically_selected(): void
    {
        $user = User::factory()->create();
        $patientId = $this->ownedPatient($user, 'ملف واحد');
        $this->linkTelegram($user, 9302);

        $response = $this->sendCallback(3002, 9302, 'patients');
        $this->assertSame(200, $response->status(), (string) DB::table('telegram_update_receipts')->where('update_id', 3002)->value('error_category'));
        $this->assertSame($patientId, (int) DB::table('telegram_accounts')->where('telegram_id', 9302)->value('selected_patient_profile_id'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'ملف واحد')
            && str_contains($request['text'], 'مساحة المريض')
            && count($request['reply_markup']['inline_keyboard']) === 4);
    }

    public function test_multiple_eligible_profiles_show_keyboard_and_valid_selection_persists(): void
    {
        $user = User::factory()->create();
        $first = $this->ownedPatient($user, 'ملفي');
        $second = $this->representedPatient($user, 'ملف ممثل');
        $this->linkTelegram($user, 9303);

        $this->sendCallback(3003, 9303, 'patients')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && count($request['reply_markup']['inline_keyboard']) === 4);
        $this->sendCallback(3004, 9303, 'patient_select:'.$second)->assertOk();
        $this->assertSame($second, (int) DB::table('telegram_accounts')->where('telegram_id', 9303)->value('selected_patient_profile_id'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'ملف ممثل'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'مساحة المريض')
            && $request['reply_markup']['inline_keyboard'][3][1]['callback_data'] === 'main_menu');
        $this->assertNotSame($first, $second);

        $this->sendCallback(3011, 9303, 'patient_current')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الملف المحدد حالياً: ملف ممثل'));
    }

    public function test_workspace_callback_shows_current_trusted_patient_and_change_patient_flow(): void
    {
        $user = User::factory()->create();
        $patientId = $this->ownedPatient($user, 'ملف مساحة العمل');
        $this->linkTelegram($user, 9310, $patientId);

        $this->sendCallback(3020, 9310, 'workspace')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الملف المحدد حالياً: ملف مساحة العمل')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'glucose');

        $this->sendCallback(3021, 9310, 'patient_change')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم اختيار ملف المريض: ملف مساحة العمل')
            && str_contains($request['text'], 'مساحة المريض'));
    }

    public function test_manual_link_success_immediately_selects_the_only_eligible_patient_and_opens_workspace(): void
    {
        $user = User::factory()->create();
        $patientId = $this->ownedPatient($user, 'ملف الربط');
        $this->linkTelegramOperationAndSubmitOtp($user, 9311, 3040);

        $this->assertSame($patientId, (int) DB::table('telegram_accounts')->where('telegram_id', 9311)->value('selected_patient_profile_id'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم ربط حسابك في سند بنجاح.')
            && str_contains($request['text'], 'تم اختيار ملف المريض: ملف الربط')
            && str_contains($request['text'], 'مساحة المريض')
            && ! str_contains($request['text'], 'لربط تيليجرام')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'glucose');
    }

    public function test_manual_link_success_with_multiple_patients_immediately_shows_selection_keyboard(): void
    {
        $user = User::factory()->create();
        $first = $this->ownedPatient($user, 'ملف أول');
        $second = $this->representedPatient($user, 'ملف ثان');
        $this->linkTelegramOperationAndSubmitOtp($user, 9312, 3041);

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم ربط حسابك في سند بنجاح.')
            && str_contains($request['text'], 'اختر ملف المريض')
            && in_array('patient_select:'.$first, collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all(), true)
            && in_array('patient_select:'.$second, collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all(), true));
    }

    public function test_workspace_keyboard_uses_distinct_icons_and_does_not_claim_a_telegram_smart_summary_action(): void
    {
        $keyboard = app(\App\Modules\Telegram\Application\TelegramMessageFormatter::class)->patientWorkspaceKeyboard();
        $buttons = array_merge(...$keyboard['inline_keyboard']);
        $labels = array_column($buttons, 'text');

        foreach ([
            '🩸 تسجيل قياس السكر', '❤️ تسجيل قياس ضغط الدم', '🤖 المساعد الذكي', '📊 التحليلات',
            '💊 إدارة الأدوية — قريباً', '🔔 الإشعارات — قريباً', '👥 تغيير المريض', '🏠 القائمة الرئيسية',
        ] as $expectedLabel) {
            $this->assertContains($expectedLabel, $labels);
        }

        $this->assertSame(1, count(array_filter($buttons, static fn (array $button): bool => $button['callback_data'] === 'analytics')));
        $this->assertFalse(collect($labels)->contains(fn (string $label): bool => str_contains($label, 'الملخص الذكي')));
    }

    public function test_user_can_change_selection_and_inaccessible_or_stale_profile_is_rejected(): void
    {
        $user = User::factory()->create();
        $this->ownedPatient($user, 'ملف أول');
        $second = $this->representedPatient($user, 'ملف ثان');
        $outsider = User::factory()->create();
        $foreign = $this->ownedPatient($outsider, 'ملف خاص');
        $this->linkTelegram($user, 9304);

        $this->sendCallback(3005, 9304, 'patients')->assertOk();
        $this->sendCallback(3006, 9304, 'patient_select:'.$second)->assertOk();
        $this->sendCallback(3007, 9304, 'patients')->assertOk();
        $this->sendCallback(3008, 9304, 'patient_select:'.$foreign)->assertOk();
        $this->assertSame($second, (int) DB::table('telegram_accounts')->where('telegram_id', 9304)->value('selected_patient_profile_id'));
        $this->sendCallback(3009, 9304, 'patient_select:999999')->assertOk();
        $this->assertSame($second, (int) DB::table('telegram_accounts')->where('telegram_id', 9304)->value('selected_patient_profile_id'));
    }

    public function test_no_eligible_profiles_sends_message_without_selection(): void
    {
        $user = User::factory()->create();
        $this->linkTelegram($user, 9305);
        $response = $this->sendCallback(3010, 9305, 'patients');
        $response->assertOk();
        $this->assertNull(DB::table('telegram_accounts')->where('telegram_id', 9305)->value('selected_patient_profile_id'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لا توجد ملفات مرضى'));
    }

    public function test_unlink_removes_telegram_account_and_selection(): void
    {
        $user = User::factory()->create();
        $patientId = $this->ownedPatient($user, 'ملف محذوف بالربط');
        $this->linkTelegram($user, 9306, $patientId);
        $this->actingAs($user)->delete(route('telegram.link.destroy'))->assertRedirect();
        $this->assertDatabaseMissing('telegram_accounts', ['telegram_id' => 9306]);

        foreach (['bp', 'assistant', 'analytics'] as $index => $action) {
            $this->sendCallback(3030 + $index, 9306, $action)->assertOk();
        }
        $protectedReplies = Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 9306
            && str_contains($request['text'], 'يجب ربط حسابك'));
        $this->assertCount(3, $protectedReplies);
    }

    private function sendCallback(int $updateId, int $telegramId, string $data)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::SECRET)->postJson('/api/v1/telegram/webhook', [
            'update_id' => $updateId,
            'callback_query' => [
                'id' => 'selection-'.$updateId,
                'from' => ['id' => $telegramId],
                'data' => $data,
                'message' => ['chat' => ['id' => $telegramId, 'type' => 'private']],
            ],
        ]);
    }

    private function linkTelegramOperationAndSubmitOtp(User $user, int $telegramId, int $updateId): void
    {
        $operation = app(TelegramAccountLinkingService::class)->start((int) $user->id);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::SECRET)->postJson('/api/v1/telegram/webhook', [
            'update_id' => $updateId,
            'message' => [
                'from' => ['id' => $telegramId],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'text' => $operation['otp'],
            ],
        ])->assertOk();
    }

    private function linkTelegram(User $user, int $telegramId, ?int $selectedPatientId = null): void
    {
        DB::table('telegram_accounts')->insert([
            'user_id' => $user->id, 'telegram_id' => $telegramId,
            'selected_patient_profile_id' => $selectedPatientId, 'linked_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ownedPatient(User $user, string $name): int
    {
        $personal = $this->personalProfile($user, $name, ['patient', 'caregiver']);
        CaregiverProfile::query()->firstOrCreate(['personal_profile_id' => $personal->id]);

        return (int) PatientProfile::query()->create([
            'personal_profile_id' => $personal->id,
            'patient_number' => 'P'.str_pad((string) (PatientProfile::query()->count() + 1), 7, '0', STR_PAD_LEFT),
            'created_by_user_id' => $user->id,
        ])->id;
    }

    private function representedPatient(User $representative, string $name): int
    {
        $caregiver = $this->personalProfile($representative, 'Caregiver', ['caregiver']);
        CaregiverProfile::query()->firstOrCreate(['personal_profile_id' => $caregiver->id]);
        $patientOwner = User::factory()->create();
        $patientProfile = $this->personalProfile($patientOwner, $name, ['patient']);
        $patient = PatientProfile::query()->create([
            'personal_profile_id' => $patientProfile->id,
            'patient_number' => 'P'.str_pad((string) (PatientProfile::query()->count() + 1), 7, '0', STR_PAD_LEFT),
            'created_by_user_id' => $patientOwner->id,
        ]);
        AuthorizedRepresentativeAssignment::query()->create([
            'patient_profile_id' => $patient->id, 'representative_user_id' => $representative->id,
            'assigned_by_user_id' => $patientOwner->id, 'assigned_at' => now(),
        ]);
        $relationship = CareRelationship::query()->create([
            'patient_profile_id' => $patient->id, 'caregiver_user_id' => $representative->id,
            'status' => 'ACTIVE', 'activated_at' => now(),
        ]);
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id, 'permission_group' => PermissionGroup::HealthDataView->value,
        ]);

        return (int) $patient->id;
    }

    private function personalProfile(User $user, string $name, array $roles): PersonalProfile
    {
        $existing = PersonalProfile::query()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $profile = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => $name, 'profile_completion_status' => 'incomplete',
        ]);
        app(InitialRoleSelectionContract::class)->replaceForProfile((int) $profile->id, $roles);
        $profile->forceFill([
            'date_of_birth' => '1990-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete',
        ])->save();

        return $profile;
    }
}
