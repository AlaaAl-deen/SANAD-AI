<?php

namespace Tests\Feature\Telegram;

use App\Models\User;
use App\Modules\Intelligence\Application\AnalyticsConversationReceiver;
use App\Modules\Intelligence\Exceptions\InvalidAnalyticsSelectionException;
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

final class TelegramAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'synthetic-analytics-webhook-secret';

    private int $updateId = 9100;

    private int $telegramId = 9900;

    private $analytics;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.bot_token' => 'synthetic-analytics-bot-token',
            'cache.default' => 'array',
        ]);
        Cache::store('array')->flush();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $this->analytics = \Mockery::mock(AnalyticsConversationReceiver::class);
        $this->app->instance(AnalyticsConversationReceiver::class, $this->analytics);
    }

    public function test_opening_analytics_offers_existing_periods_and_comparison_options(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'اختر فترة ملخص التحليلات')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'analytics_period:7d'
            && $request['reply_markup']['inline_keyboard'][1][0]['callback_data'] === 'analytics_period:90d'
            && $request['reply_markup']['inline_keyboard'][2][0]['callback_data'] === 'analytics_period:custom'
            && $request['reply_markup']['inline_keyboard'][3][0]['callback_data'] === 'analytics_compare:7d');
        $this->analytics->shouldNotHaveReceived('analyze');
    }

    public function test_back_to_workspace_invalidates_old_analytics_period_keyboard(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->sendCallback($telegramId, 'workspace')->assertOk();
        $this->sendCallback($telegramId, 'analytics_period:7d')->assertOk();

        $this->analytics->shouldNotHaveReceived('analyze');
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'انتهت صلاحية خيار الفترة'));
    }

    public function test_period_request_uses_linked_account_selected_patient_and_aden_timezone(): void
    {
        [$user, $patientId, $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->withArgs(function ($principal, int $receivedPatientId, array $selection) use ($user, $patientId): bool {
            return $principal instanceof User
                && (int) $principal->getAuthIdentifier() === (int) $user->id
                && $receivedPatientId === $patientId
                && $selection === ['period' => '30d', 'timezone' => 'Asia/Aden', 'include_comparison' => false];
        })->andReturn($this->analyticsResponse(3, 2));

        $this->sendCallback($telegramId, 'analytics_period:30d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'آخر 30 يوماً')
            && str_contains($request['text'], 'ضغط الدم 3، سكر الدم 2')
            && str_contains($request['text'], '121.5')
            && str_contains($request['text'], 'سكر الدم (mmol/L): المتوسط 5.275'));
    }

    public function test_comparison_period_uses_existing_comparison_contract_and_formats_supported_trends(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->withArgs(static fn ($principal, int $patientId, array $selection): bool =>
            $selection === ['period' => '7d', 'timezone' => 'Asia/Aden', 'include_comparison' => true]
        )->andReturn($this->analyticsResponse(4, 1, completedTrend: true));

        $this->sendCallback($telegramId, 'analytics_compare:7d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'مقارنة بالفترة السابقة')
            && str_contains($request['text'], 'الاتجاهات: الانقباضي: أقل (-5.5)'));
    }

    public function test_custom_range_uses_existing_date_contract_and_aden_timezone(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->sendCallback($telegramId, 'analytics_period:custom')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->withArgs(static fn ($principal, int $patientId, array $selection): bool =>
            $selection === [
                'period' => 'custom', 'timezone' => 'Asia/Aden',
                'start_date' => '2026-11-01', 'end_date' => '2026-11-14', 'include_comparison' => false,
            ]
        )->andReturn($this->analyticsResponse(2, 1));

        $this->sendMessage($telegramId, '2026-11-01 2026-11-14')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الفترة 2026-11-01 — 2026-11-14'));
    }

    public function test_custom_range_validation_error_is_returned_safely(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->sendCallback($telegramId, 'analytics_period:custom')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->andThrow(new InvalidAnalyticsSelectionException('private range detail'));

        $this->sendMessage($telegramId, '2025-01-01 2026-12-31')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'التواريخ أو طول الفترة غير صالح')
            && ! str_contains($request['text'], 'private range detail'));
    }

    public function test_unlinked_account_receives_linking_instructions(): void
    {
        $this->sendCallback($this->nextTelegramId(), 'analytics')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'يجب ربط حسابك النشط'));
        $this->analytics->shouldNotHaveReceived('analyze');
    }

    public function test_missing_selected_patient_is_directed_to_patient_selection(): void
    {
        [, , $telegramId] = $this->linkedOwner(selected: false);
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'اختر ملف المريض أولاً')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'patients');
        $this->analytics->shouldNotHaveReceived('analyze');
    }

    public function test_inaccessible_selected_patient_is_cleared_and_not_analyzed(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        [, $foreignPatientId] = $this->newPatientOwner();
        DB::table('telegram_accounts')->where('telegram_id', $telegramId)->update(['selected_patient_profile_id' => $foreignPatientId]);

        $this->sendCallback($telegramId, 'analytics')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لم يعد بإمكانك الوصول إلى الملف المحدد')
            && $request['reply_markup']['inline_keyboard'][0][0]['callback_data'] === 'patients');
        $this->assertNull(DB::table('telegram_accounts')->where('telegram_id', $telegramId)->value('selected_patient_profile_id'));
        $this->analytics->shouldNotHaveReceived('analyze');
    }

    public function test_invalid_or_outdated_period_callback_is_handled_without_analysis(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics_period:14d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'انتهت صلاحية خيار الفترة'));
        $this->analytics->shouldNotHaveReceived('analyze');
    }

    public function test_no_readings_response_is_presented_without_inventing_values(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->andReturn($this->analyticsResponse());

        $this->sendCallback($telegramId, 'analytics_period:7d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لا توجد قراءات مسجلة ضمن هذه الفترة')
            && str_contains($request['text'], 'ضغط الدم 0، سكر الدم 0'));
    }

    public function test_long_analytics_reply_is_split_without_truncation(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $longValue = str_repeat('9', 4100);
        $result = $this->analyticsResponse(0, 1);
        $result['metrics']['blood_glucose']['mean'] = $longValue;
        $this->analytics->shouldReceive('analyze')->once()->andReturn($result);

        $this->sendCallback($telegramId, 'analytics_period:7d')->assertOk();
        $messages = Http::recorded()->map(static fn ($record) => $record[0])
            ->filter(static fn ($request) => str_ends_with($request->url(), '/sendMessage'))
            ->values();
        $chunks = $messages->slice(-2)->values();

        $this->assertCount(2, $chunks);
        foreach ($chunks as $request) {
            $this->assertLessThanOrEqual(4000, mb_strlen($request['text'], 'UTF-8'));
        }
        $this->assertStringContainsString($longValue, $chunks->pluck('text')->implode(''));
        $this->assertArrayNotHasKey('reply_markup', $chunks[0]->data());
        $this->assertArrayHasKey('reply_markup', $chunks[1]->data());
    }

    public function test_invalid_period_exception_and_service_failure_have_safe_arabic_responses(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->andThrow(new InvalidAnalyticsSelectionException('private detail'));
        $this->sendCallback($telegramId, 'analytics_period:7d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'الفترة المختارة غير صالحة')
            && ! str_contains($request['text'], 'private detail'));

        $this->analytics->shouldReceive('analyze')->once()->andThrow(new \RuntimeException('private upstream detail'));
        $this->sendCallback($telegramId, 'analytics_period:30d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تعذر إعداد التحليلات حالياً')
            && ! str_contains($request['text'], 'private upstream detail'));
    }

    public function test_main_menu_and_cancel_exit_analytics_mode(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->sendMessage($telegramId, '/menu')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage') && $request['text'] === 'القائمة الرئيسية:');

        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->sendCallback($telegramId, 'analytics_cancel')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم إلغاء التحليلات'));
    }

    public function test_expired_analytics_period_session_returns_clear_message(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->travel(16)->minutes();
        $this->sendCallback($telegramId, 'analytics_period:7d')->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'انتهت جلسة التحليلات'));
        $this->analytics->shouldNotHaveReceived('analyze');
    }

    public function test_repeated_analytics_update_does_not_run_analysis_twice(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->andReturn($this->analyticsResponse(1, 1));
        $update = $this->callbackUpdate($telegramId, 'analytics_period:7d');
        $this->webhook($update)->assertOk();
        $sentCount = Http::recorded()->count();
        $this->webhook($update)->assertOk();

        $this->assertSame($sentCount, Http::recorded()->count());
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, DB::table('telegram_update_receipts')->where('update_id', $update['update_id'])->value('status'));
    }

    public function test_cached_analytics_retry_revalidates_access_before_replaying_response(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->analytics->shouldReceive('analyze')->once()->andReturn($this->analyticsResponse(1, 0));
        $service = app(\App\Modules\Telegram\Application\TelegramAnalyticsService::class);
        $cached = $service->handleCallback(999_001, $telegramId, 'analytics_period:7d');
        $this->assertStringContainsString('121.5', $cached['text']);
        [, $foreignPatientId] = $this->newPatientOwner();
        DB::table('telegram_accounts')->where('telegram_id', $telegramId)->update(['selected_patient_profile_id' => $foreignPatientId]);

        $replayed = $service->handleCallback(999_001, $telegramId, 'analytics_period:7d');
        $this->assertStringContainsString('لم يعد بإمكانك الوصول إلى الملف المحدد', $replayed['text']);
        $this->assertStringNotContainsString('121.5', $replayed['text']);
    }

    public function test_switching_to_blood_pressure_recording_does_not_consume_reading_as_analytics_input(): void
    {
        [, , $telegramId] = $this->linkedOwner();
        $this->sendCallback($telegramId, 'analytics')->assertOk();
        $this->sendCallback($telegramId, 'bp')->assertOk();
        $this->sendMessage($telegramId, '120')->assertOk();

        $this->analytics->shouldNotHaveReceived('analyze');
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'أدخل ضغط الدم الانبساطي'));
    }

    private function linkedOwner(bool $selected = true): array
    {
        [$user, $patientId] = $this->newPatientOwner();
        $telegramId = $this->nextTelegramId();
        $this->link($user, $telegramId, $selected ? $patientId : null);

        return [$user, $patientId, $telegramId];
    }

    private function newPatientOwner(): array
    {
        $user = User::factory()->create();
        $personal = PersonalProfile::query()->create([
            'user_id' => $user->id, 'full_name' => 'Synthetic patient', 'profile_completion_status' => 'incomplete',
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

    /** @return array<string, mixed> */
    private function analyticsResponse(int $pressureCount = 0, int $glucoseCount = 0, bool $completedTrend = false): array
    {
        $stat = static fn (int $count, mixed $mean): array => [
            'reading_count' => $count, 'mean' => $mean, 'minimum' => $count > 0 ? $mean : null,
            'maximum' => $count > 0 ? $mean : null,
        ];
        $trend = static fn (): array => $completedTrend
            ? ['status' => 'complete', 'delta' => -5.5, 'percent_delta' => -4.3, 'direction' => 'lower']
            : ['status' => 'not_requested', 'delta' => null, 'percent_delta' => null, 'direction' => null];

        return [
            'status' => $pressureCount + $glucoseCount > 0 ? 'complete' : 'insufficient_data',
            'metrics' => [
                'blood_pressure' => [
                    'reading_count' => $pressureCount, 'unit' => 'mmHg',
                    'systolic' => $stat($pressureCount, $pressureCount > 0 ? 121.5 : null),
                    'diastolic' => $stat($pressureCount, $pressureCount > 0 ? 80 : null),
                    'pulse' => $stat($pressureCount, $pressureCount > 0 ? 72 : null),
                ],
                'blood_glucose' => [
                    'reading_count' => $glucoseCount, 'unit' => 'mmol/L',
                    'mean' => $glucoseCount > 0 ? '5.275' : null,
                    'minimum' => $glucoseCount > 0 ? '4.100' : null,
                    'maximum' => $glucoseCount > 0 ? '6.000' : null,
                ],
            ],
            'trends' => ['systolic' => $trend(), 'diastolic' => $trend(), 'pulse' => $trend(), 'blood_glucose' => $trend()],
            'data_quality' => ['day_coverage' => ['current' => [
                'blood_pressure' => ['fully_missing_days' => [], 'partial_coverage_days' => []],
                'blood_glucose' => ['fully_missing_days' => [], 'partial_coverage_days' => []],
            ]]],
        ];
    }

    private function sendCallback(int $telegramId, string $data)
    {
        return $this->webhook($this->callbackUpdate($telegramId, $data));
    }

    private function callbackUpdate(int $telegramId, string $data): array
    {
        $id = $this->updateId++;

        return ['update_id' => $id, 'callback_query' => [
            'id' => 'synthetic-analytics-callback-'.$id,
            'from' => ['id' => $telegramId], 'data' => $data,
            'message' => ['chat' => ['id' => $telegramId, 'type' => 'private']],
        ]];
    }

    private function sendMessage(int $telegramId, string $text)
    {
        return $this->webhook(['update_id' => $this->updateId++, 'message' => [
            'from' => ['id' => $telegramId], 'chat' => ['id' => $telegramId, 'type' => 'private'], 'text' => $text,
        ]]);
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
