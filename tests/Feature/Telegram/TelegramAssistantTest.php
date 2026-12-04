<?php

namespace Tests\Feature\Telegram;

use App\Models\User;
use App\Modules\CareNetwork\Domain\PermissionGroup;
use App\Modules\CareNetwork\Models\CareRelationship;
use App\Modules\CareNetwork\Models\CareRelationshipPermission;
use App\Modules\Intelligence\Application\AssistantConversationReceiver;
use App\Modules\Telegram\Models\TelegramUpdateReceipt;
use App\Modules\UserManagement\Contracts\InitialRoleSelectionContract;
use App\Modules\UserManagement\Models\CaregiverProfile;
use App\Modules\UserManagement\Models\PatientProfile;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

final class TelegramAssistantTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'synthetic-assistant-webhook-secret';

    private int $updateId = 8000;

    private int $telegramId = 9800;

    private $assistant;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.bot_token' => 'synthetic-assistant-bot-token',
            'cache.default' => 'array',
        ]);
        Cache::store('array')->flush();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->assistant = Mockery::mock(AssistantConversationReceiver::class);
        $this->app->instance(AssistantConversationReceiver::class, $this->assistant);
    }

    public function test_opening_assistant_mode_prompts_for_arabic_question_and_has_exit_controls(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'أرسل سؤالك الصحي باللغة العربية')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'assistant_cancel'
            && $request['reply_markup']['inline_keyboard'][1][0]['callback_data'] === 'workspace'
            && $request['reply_markup']['inline_keyboard'][2][1]['callback_data'] === 'main_menu');
        $this->assistant->shouldNotHaveReceived('receive');
    }

    public function test_back_to_workspace_clears_assistant_conversation(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->sendCallback($telegramId, 'workspace')->assertOk();
        $this->sendMessage($telegramId, 'هل يمكنك متابعة السؤال السابق؟')->assertOk();

        $this->assistant->shouldNotHaveReceived('receive');
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الملف المحدد حالياً'));
    }

    public function test_arabic_question_is_sent_to_existing_application_service_with_linked_identity_and_patient(): void
    {
        [$user, $patientId, $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->assistant->shouldReceive('receive')->once()->withArgs(function ($principal, int $receivedPatientId, array $input) use ($user, $patientId): bool {
            return $principal instanceof User
                && (int) $principal->getAuthIdentifier() === (int) $user->id
                && $receivedPatientId === $patientId
                && $input === ['message' => 'ما آخر قراءة ضغط لدي؟', 'timezone' => 'Asia/Aden'];
        })->andReturn([
            'status' => 'completed', 'explanation' => 'آخر قراءة ضغط مسجلة هي 120/80 mmHg.',
            'conversation_context' => 'synthetic-context-token',
        ]);

        $this->sendMessage($telegramId, 'ما آخر قراءة ضغط لدي؟')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['text'] === 'آخر قراءة ضغط مسجلة هي 120/80 mmHg.');
    }

    public function test_follow_up_context_is_reused_without_creating_an_assistant_engine(): void
    {
        [, $patientId, $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->assistant->shouldReceive('receive')->once()
            ->withArgs(fn ($principal, int $receivedPatientId, array $input): bool => $receivedPatientId === $patientId
                && $input === ['message' => 'ما متوسط السكر خلال هذا الأسبوع؟', 'timezone' => 'Asia/Aden'])
            ->andReturn([
                'status' => 'completed', 'explanation' => 'متوسط السكر خلال الأسبوع هو 5.2 mmol/L.',
                'conversation_context' => 'new-one-use-context-token',
            ]);
        $this->sendMessage($telegramId, 'ما متوسط السكر خلال هذا الأسبوع؟')->assertOk();

        $this->assistant->shouldReceive('receive')->once()->withArgs(function ($principal, int $receivedPatientId, array $input) use ($patientId): bool {
            return $receivedPatientId === $patientId
                && $input === [
                    'message' => 'قارنها بالأسبوع الماضي',
                    'timezone' => 'Asia/Aden',
                    'context_token' => 'new-one-use-context-token',
                ];
        })->andReturn(['status' => 'completed', 'explanation' => 'المتوسط هذا الأسبوع أقل.']);
        $this->sendMessage($telegramId, 'قارنها بالأسبوع الماضي')->assertOk();
    }

    public function test_unlinked_telegram_account_cannot_open_assistant(): void
    {
        $this->sendCallback(9899, 'assistant')->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'ربط حسابك النشط'));
        $this->assistant->shouldNotHaveReceived('receive');
    }

    public function test_missing_selected_patient_directs_user_to_patient_selection(): void
    {
        [, , $telegramId] = $this->linkedOwner(false);
        $this->sendCallback($telegramId, 'assistant')->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'اختر ملف المريض أولاً')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'patients');
        $this->assistant->shouldNotHaveReceived('receive');
    }

    public function test_selected_patient_must_be_accessible_before_assistant_starts(): void
    {
        [$user, , $telegramId] = $this->linkedOwner();
        [, $foreignPatientId] = $this->newPatientOwner();
        DB::table('telegram_accounts')->where('user_id', $user->id)->update(['selected_patient_profile_id' => $foreignPatientId]);

        $this->sendCallback($telegramId, 'assistant')->assertOk();

        $this->assertNull(DB::table('telegram_accounts')->where('user_id', $user->id)->value('selected_patient_profile_id'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لم يعد بإمكانك الوصول إلى الملف المحدد'));
        $this->assistant->shouldNotHaveReceived('receive');
    }

    public function test_health_data_view_access_is_revalidated_for_every_assistant_request(): void
    {
        [$caregiver, $patientId, $telegramId, $relationship] = $this->linkedCaregiverWithViewPermission();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        CareRelationshipPermission::query()->where('care_relationship_id', $relationship->id)->delete();
        $this->assistant->shouldNotHaveReceived('receive');

        $this->sendMessage($telegramId, 'ما آخر قراءة ضغط؟')->assertOk();
        $this->assistant->shouldNotHaveReceived('receive');
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لم يعد بإمكانك الوصول إلى الملف المحدد'));
        $this->assertNull(DB::table('telegram_accounts')->where('user_id', $caregiver->id)->value('selected_patient_profile_id'));
        $this->assertNotSame(0, $patientId);
    }

    public function test_invalid_and_oversized_questions_are_rejected_without_calling_assistant(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->sendMessage($telegramId, 'What is my last reading?')->assertOk();
        $this->sendMessage($telegramId, str_repeat('س', 1001))->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'أرسل سؤالك باللغة العربية'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'السؤال طويل')
            && str_contains($request['text'], '1000 حرف'));
        $this->assistant->shouldNotHaveReceived('receive');
    }

    public function test_assistant_failure_and_unexpected_exception_are_returned_safely(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->assistant->shouldReceive('receive')->once()->andReturn([
            'status' => 'error', 'message' => 'تعذر الوصول إلى المساعد حالياً. حاول لاحقاً.',
        ]);
        $this->sendMessage($telegramId, 'كيف كانت قراءاتي؟')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تعذر الوصول إلى المساعد حالياً'));

        $this->assistant->shouldReceive('receive')->once()->andThrow(new \RuntimeException('synthetic-provider-secret'));
        $this->sendMessage($telegramId, 'ما جودة بياناتي؟')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تعذر الوصول إلى المساعد حالياً')
            && ! str_contains($request['text'], 'synthetic-provider-secret'));

        $this->assistant->shouldReceive('receive')->once()->andReturn([
            'status' => 'completed', 'explanation' => '   ',
        ]);
        $this->sendMessage($telegramId, 'ما معنى هذه النتيجة؟')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تعذر إعداد إجابة مناسبة حالياً'));
    }

    public function test_long_assistant_response_is_split_without_truncation(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $longResponse = str_repeat('سؤال وجواب. ', 500);
        $this->assistant->shouldReceive('receive')->once()->andReturn([
            'status' => 'completed', 'explanation' => $longResponse,
        ]);

        $this->sendMessage($telegramId, 'اشرح لي قراءاتي الصحية')->assertOk();
        $parts = Http::recorded()
            ->map(static fn ($record) => $record[0])
            ->filter(static fn ($request) => str_ends_with($request->url(), '/sendMessage'))
            ->pluck('text')
            ->filter(static fn ($text) => $text !== 'أرسل سؤالك الصحي باللغة العربية. يمكنك استخدام /menu للعودة إلى القائمة أو إلغاء وضع المساعد.')
            ->values();
        $this->assertGreaterThan(1, $parts->count());
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual(4000, mb_strlen($part, 'UTF-8'));
        }
        $this->assertSame(trim($longResponse), $parts->implode(''));
        $lastRequest = Http::recorded()->map(static fn ($record) => $record[0])
            ->filter(static fn ($request) => str_ends_with($request->url(), '/sendMessage'))
            ->last();
        $this->assertSame('assistant_cancel', $lastRequest['reply_markup']['inline_keyboard'][0][0]['callback_data']);
    }

    public function test_menu_and_cancel_leave_assistant_mode_and_bp_still_uses_reading_flow(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->sendMessage($telegramId, '120')->assertOk();
        $this->assertSame(0, \App\Modules\HealthData\Models\BloodPressureReading::query()->count());
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'أدخل ضغط الدم الانبساطي'));
        $this->assistant->shouldNotHaveReceived('receive');

        $this->sendMessage($telegramId, '/menu')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['text'] === 'القائمة الرئيسية:');
    }

    public function test_repeated_successful_update_does_not_call_assistant_twice(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->assistant->shouldReceive('receive')->once()->andReturn([
            'status' => 'completed', 'explanation' => 'الإجابة التجريبية.',
        ]);
        $update = $this->messageUpdate($telegramId, 'ما معنى قراءة الضغط؟');
        $this->webhook($update)->assertOk();
        $sentCount = Http::recorded()->count();
        $this->webhook($update)->assertOk();
        $this->assertSame($sentCount, Http::recorded()->count());
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, DB::table('telegram_update_receipts')->where('update_id', $update['update_id'])->value('status'));
    }

    public function test_expired_assistant_mode_returns_clear_arabic_message(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'assistant')->assertOk();
        $this->travel(16)->minutes();
        $this->sendMessage($telegramId, 'ما آخر قراءة؟')->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'انتهت جلسة المساعد الذكي')
            && count($request['reply_markup']['inline_keyboard']) === 4);
        $this->assistant->shouldNotHaveReceived('receive');
    }

    private function linkedOwner(bool $selected = true): array
    {
        [$user, $patientId] = $this->newPatientOwner();
        $telegramId = $this->nextTelegramId();
        $this->link($user, $telegramId, $selected ? $patientId : null);

        return [$user, $patientId, $telegramId];
    }

    private function linkedCaregiverWithViewPermission(): array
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
        CareRelationshipPermission::query()->create([
            'care_relationship_id' => $relationship->id,
            'permission_group' => PermissionGroup::HealthDataView->value,
        ]);
        $telegramId = $this->nextTelegramId();
        $this->link($caregiver, $telegramId, $patientId);

        return [$caregiver, $patientId, $telegramId, $relationship];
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

    private function callbackUpdate(int $telegramId, string $data): array
    {
        $id = $this->updateId++;

        return [
            'update_id' => $id,
            'callback_query' => [
                'id' => 'synthetic-assistant-callback-'.$id,
                'from' => ['id' => $telegramId],
                'data' => $data,
                'message' => ['chat' => ['id' => $telegramId, 'type' => 'private']],
            ],
        ];
    }

    private function sendMessage(int $telegramId, string $text)
    {
        return $this->webhook($this->messageUpdate($telegramId, $text));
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
