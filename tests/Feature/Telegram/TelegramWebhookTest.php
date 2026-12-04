<?php

namespace Tests\Feature\Telegram;

use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use App\Modules\Telegram\Application\TelegramAccountLinkingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Events\QueryExecuted;
use App\Modules\Telegram\Models\TelegramUpdateReceipt;
use Illuminate\Http\Client\ConnectionException;
use RuntimeException;
use Tests\TestCase;

final class TelegramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'synthetic-webhook-secret-for-tests';

    private const TOKEN = 'synthetic-bot-token-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.webhook_secret' => self::SECRET,
            'services.telegram.bot_token' => self::TOKEN,
        ]);
        Http::preventStrayRequests();
    }

    public function test_valid_secret_processes_unlinked_start_and_sends_onboarding(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);

        $response = $this->webhook($this->startUpdate(1001));

        $response->assertOk()->assertExactJson(['ok' => true]);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 77
            && str_contains($request['text'], 'أنشئ حساباً في منصة سند')
            && str_contains($request['text'], 'صفحة الملف الشخصي')
            && str_contains($request['text'], 'رابط الربط')
            && collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all()
                === ['link_manual']);
        $receipt = DB::table('telegram_update_receipts')->where('update_id', 1001)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $receipt->status);
        $this->assertNotNull($receipt->processed_at);
        $this->assertSame(1, (int) $receipt->attempt_count);
        $this->assertEqualsCanonicalizing([
            'update_id', 'created_at', 'processed_at', 'status', 'attempt_count', 'claimed_at',
            'claim_token', 'error_category', 'response_sent_at', 'callback_acknowledged_at', 'updated_at',
        ], Schema::getColumnListing('telegram_update_receipts'));
        $this->assertSame(64, strlen($receipt->claim_token));
        $this->assertStringNotContainsString($receipt->claim_token, $response->getContent());
        $this->assertNotNull($receipt->response_sent_at);
    }

    public function test_linked_user_start_displays_dedicated_main_menu(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        DB::table('telegram_accounts')->insert([
            'user_id' => $user->id,
            'telegram_id' => 77,
            'linked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->webhook($this->startUpdate(1001))->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'مرحباً بعودتك إلى بوت سند')
            && ! str_contains($request['text'], 'لربط تيليجرام')
            && count($request['reply_markup']['inline_keyboard']) === 2
            && collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all()
                === ['patients', 'about']);
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, DB::table('telegram_update_receipts')->where('update_id', 1001)->value('status'));
    }

    public function test_linked_main_menu_patient_action_uses_existing_selection_service(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        DB::table('telegram_accounts')->insert([
            'user_id' => $user->id,
            'telegram_id' => 77,
            'linked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->webhook($this->startUpdate(1013))->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all()
                === ['patients', 'about']);

        $this->webhook([
            'update_id' => 1014,
            'callback_query' => [
                'id' => 'linked-patient-menu-action',
                'from' => ['id' => 77],
                'data' => 'patients',
                'message' => ['chat' => ['id' => 77, 'type' => 'private']],
            ],
        ])->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لا توجد ملفات مرضى متاحة لحسابك حالياً'));
    }

    public function test_information_callback_returns_only_project_facts(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        DB::table('telegram_accounts')->insert([
            'user_id' => $user->id,
            'telegram_id' => 77,
            'linked_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->webhook([
            'update_id' => 1015,
            'callback_query' => [
                'id' => 'about-bot',
                'from' => ['id' => 77],
                'data' => 'about',
                'message' => ['chat' => ['id' => 77, 'type' => 'private']],
            ],
        ])->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'about-bot');
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'سند منصة للرعاية الصحية الأسرية')
            && str_contains($request['text'], 'تنظيم ومتابعة الرعاية الصحية للأسرة')
            && str_contains($request['text'], 'تسجيل قراءات السكر')
            && str_contains($request['text'], 'تسجيل قراءات ضغط الدم')
            && str_contains($request['text'], 'المساعد الذكي')
            && str_contains($request['text'], 'التحليلات')
            && str_contains($request['text'], 'صفحة الملف الشخصي')
            && str_contains($request['text'], 'رمز OTP')
            && ! str_contains($request['text'], 'الأدوية')
            && ! str_contains($request['text'], 'الإشعارات')
            && ! str_contains($request['text'], 'https://'));
    }

    public function test_manual_linking_prompt_leads_to_existing_otp_completion_flow(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $credentials = app(TelegramAccountLinkingService::class)->start((int) $user->id);

        $this->webhook($this->startUpdate(1050))->assertOk();
        $this->webhook([
            'update_id' => 1051,
            'callback_query' => [
                'id' => 'manual-link-callback',
                'from' => ['id' => 77],
                'data' => 'link_manual',
                'message' => ['chat' => ['id' => 77, 'type' => 'private']],
            ],
        ])->assertOk();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'رمز التحقق المكوّن من ستة أرقام')
            && str_contains($request['text'], 'صفحة الملف الشخصي')
            && str_contains($request['text'], 'رابط الربط')
            && ! str_contains($request['text'], $credentials['otp']));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'manual-link-callback');

        $this->webhook([
            'update_id' => 1052,
            'message' => [
                'from' => ['id' => 77],
                'chat' => ['id' => 77, 'type' => 'private'],
                'text' => $credentials['otp'],
            ],
        ])->assertOk();

        $this->assertDatabaseHas('telegram_accounts', ['user_id' => $user->id, 'telegram_id' => 77]);
        $this->assertNotNull(DB::table('telegram_link_operations')->where('user_id', $user->id)->value('consumed_at'));
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, DB::table('telegram_update_receipts')->where('update_id', 1052)->value('status'));
    }

    public function test_missing_and_invalid_secrets_are_rejected_before_update_validation(): void
    {
        $this->postJson('/api/v1/telegram/webhook', [])->assertForbidden();
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong-secret')->postJson('/api/v1/telegram/webhook', [])->assertForbidden();
        $this->assertSame(0, DB::table('telegram_update_receipts')->count());
    }

    public function test_unconfigured_webhook_secret_fails_closed(): void
    {
        config(['services.telegram.webhook_secret' => null]);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::SECRET)
            ->postJson('/api/v1/telegram/webhook', $this->startUpdate(1002))
            ->assertForbidden();
    }

    public function test_malformed_and_unsupported_updates_are_rejected(): void
    {
        $this->webhook(['update_id' => 'bad', 'message' => ['from' => ['id' => 77], 'chat' => ['id' => 77, 'type' => 'private'], 'text' => '/start']])
            ->assertUnprocessable();
        $this->webhook(['update_id' => 1003, 'edited_message' => ['text' => '/start']])->assertUnprocessable();
        $this->webhook(['update_id' => 1009, 'message' => ['from' => ['id' => 77], 'chat' => ['id' => 77, 'type' => 'private'], 'text' => '/start'], 'edited_message' => []])->assertUnprocessable();
        $this->assertSame(0, DB::table('telegram_update_receipts')->count());
    }

    public function test_group_chat_updates_are_rejected(): void
    {
        $update = $this->startUpdate(1004);
        $update['message']['chat']['type'] = 'group';
        $this->webhook($update)->assertUnprocessable();
        $this->assertSame(0, DB::table('telegram_update_receipts')->count());
    }

    public function test_unlinked_main_menu_health_callback_is_answered_and_requires_account_linking(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->webhook([
            'update_id' => 1005,
            'callback_query' => ['id' => 'callback-1', 'from' => ['id' => 77], 'data' => 'bp', 'message' => ['chat' => ['id' => 77, 'type' => 'private']]],
        ])->assertOk();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery')
            && $request['callback_query_id'] === 'callback-1');
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 77 && str_contains($request['text'], 'ربط حسابك'));
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, DB::table('telegram_update_receipts')->where('update_id', 1005)->value('status'));
    }

    public function test_future_menu_entries_say_coming_soon(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        foreach (['medications', 'notifications'] as $index => $action) {
            $this->webhook([
                'update_id' => 1010 + $index,
                'callback_query' => ['id' => 'future-'.$index, 'from' => ['id' => 77], 'data' => $action, 'message' => ['chat' => ['id' => 77, 'type' => 'private']]],
            ])->assertOk();
        }

        Http::assertSentCount(4);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'ستتاح في مرحلة لاحقة'));
    }

    public function test_unrecognized_callback_gets_a_safe_response_and_main_menu(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->webhook([
            'update_id' => 1012,
            'callback_query' => ['id' => 'unknown-callback', 'from' => ['id' => 77], 'data' => 'old_or_unknown_action', 'message' => ['chat' => ['id' => 77, 'type' => 'private']]],
        ])->assertOk();

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/answerCallbackQuery'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'لم أتعرف على هذا الخيار')
            && count($request['reply_markup']['inline_keyboard']) === 4);
    }

    public function test_duplicate_delivery_runs_side_effects_once_and_database_claim_is_atomic(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $update = $this->startUpdate(1006);
        $this->webhook($update)->assertOk();
        $this->webhook($update)->assertOk();

        Http::assertSentCount(1);
        $receipt = DB::table('telegram_update_receipts')->where('update_id', 1006)->first();
        $this->assertSame(1, DB::table('telegram_update_receipts')->where('update_id', 1006)->count());
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $receipt->status);
        $this->assertNotNull($receipt->response_sent_at);
        $this->assertSame(1, (int) $receipt->attempt_count);
        $this->assertSame(0, DB::table('telegram_update_receipts')->insertOrIgnore([
            'update_id' => 1006, 'created_at' => now(), 'processed_at' => null,
        ]));
    }

    public function test_missing_token_and_failed_upstream_are_recorded_for_retry_without_leaking_secrets(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'synthetic upstream detail'], 500)]);
        config(['services.telegram.bot_token' => null]);
        $this->webhook($this->startUpdate(1007))->assertServiceUnavailable();
        Http::assertNothingSent();
        $this->assertSame(TelegramUpdateReceipt::STATUS_FAILED, DB::table('telegram_update_receipts')->where('update_id', 1007)->value('status'));
        $this->assertSame('telegram_delivery_failed', DB::table('telegram_update_receipts')->where('update_id', 1007)->value('error_category'));

        config(['services.telegram.bot_token' => self::TOKEN]);
        $response = $this->webhook($this->startUpdate(1008));
        $response->assertServiceUnavailable()->assertExactJson(['ok' => false]);
        Http::assertSentCount(1);
        $failed = DB::table('telegram_update_receipts')->where('update_id', 1008)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_FAILED, $failed->status);
        $this->assertNull($failed->processed_at);
        $this->assertSame('telegram_delivery_failed', $failed->error_category);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
    }

    public function test_failed_receipt_can_be_retried_and_attempt_count_advances(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false], 500)
            ->push(['ok' => true])]);
        $update = $this->startUpdate(1101);

        $this->webhook($update)->assertServiceUnavailable();
        $first = DB::table('telegram_update_receipts')->where('update_id', 1101)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_FAILED, $first->status);
        $this->assertSame(1, (int) $first->attempt_count);
        $this->assertSame('telegram_delivery_failed', $first->error_category);

        $this->webhook($update)->assertOk();
        $retried = DB::table('telegram_update_receipts')->where('update_id', 1101)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $retried->status);
        $this->assertSame(2, (int) $retried->attempt_count);
        $this->assertNull($retried->error_category);
        $this->assertNotNull($retried->processed_at);
        Http::assertSentCount(2);
    }

    public function test_failed_generic_linking_instruction_delivery_is_retryable(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false], 500)
            ->push(['ok' => true])]);
        $update = ['update_id' => 1110, 'message' => [
            'from' => ['id' => 77], 'chat' => ['id' => 77, 'type' => 'private'], 'text' => 'مرحباً',
        ]];

        $this->webhook($update)->assertServiceUnavailable();
        $failed = DB::table('telegram_update_receipts')->where('update_id', 1110)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_FAILED, $failed->status);
        $this->assertSame('telegram_delivery_failed', $failed->error_category);
        $this->assertNull($failed->response_sent_at);

        $this->webhook($update)->assertOk();
        $retried = DB::table('telegram_update_receipts')->where('update_id', 1110)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $retried->status);
        $this->assertNotNull($retried->response_sent_at);
        $this->assertSame(2, (int) $retried->attempt_count);
        Http::assertSentCount(2);
    }

    public function test_expired_processing_lease_is_reclaimed_but_active_claim_is_not(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        DB::table('telegram_update_receipts')->insert([
            'update_id' => 1102, 'status' => TelegramUpdateReceipt::STATUS_PROCESSING,
            'attempt_count' => 1, 'claimed_at' => now()->subSeconds(61), 'created_at' => now()->subMinute(),
            'updated_at' => now()->subMinute(),
        ]);
        $this->webhook($this->startUpdate(1102))->assertOk();
        $reclaimed = DB::table('telegram_update_receipts')->where('update_id', 1102)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $reclaimed->status);
        $this->assertSame(2, (int) $reclaimed->attempt_count);

        DB::table('telegram_update_receipts')->insert([
            'update_id' => 1103, 'status' => TelegramUpdateReceipt::STATUS_PROCESSING,
            'attempt_count' => 1, 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->webhook($this->startUpdate(1103))->assertServiceUnavailable();
        $this->assertSame(1, (int) DB::table('telegram_update_receipts')->where('update_id', 1103)->value('attempt_count'));
        Http::assertSentCount(1);
    }

    public function test_processed_receipt_is_never_reclaimed(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $update = $this->startUpdate(1104);
        $this->webhook($update)->assertOk();
        $this->travel(2)->minutes();
        $this->webhook($update)->assertOk();

        Http::assertSentCount(1);
        $receipt = DB::table('telegram_update_receipts')->where('update_id', 1104)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $receipt->status);
        $this->assertSame(1, (int) $receipt->attempt_count);
    }

    public function test_callback_acknowledgement_failure_does_not_skip_response_and_retry_skips_successful_response(): void
    {
        Http::fake([
            'https://api.telegram.org/*/answerCallbackQuery' => Http::sequence()->push(['ok' => false], 500)->push(['ok' => true]),
            'https://api.telegram.org/*/sendMessage' => Http::response(['ok' => true]),
        ]);
        $update = ['update_id' => 1105, 'callback_query' => [
            'from' => ['id' => 77],
            'id' => 'callback-1105', 'data' => 'analytics',
            'message' => ['chat' => ['id' => 77, 'type' => 'private']],
        ]];

        $this->webhook($update)->assertServiceUnavailable();
        $failed = DB::table('telegram_update_receipts')->where('update_id', 1105)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_FAILED, $failed->status);
        $this->assertNotNull($failed->response_sent_at);
        $this->assertNull($failed->callback_acknowledged_at);
        Http::assertSentCount(2);

        $this->webhook($update)->assertOk();
        $processed = DB::table('telegram_update_receipts')->where('update_id', 1105)->first();
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $processed->status);
        $this->assertNotNull($processed->callback_acknowledged_at);
        $this->assertSame(2, (int) $processed->attempt_count);
        Http::assertSentCount(3);
    }

    public function test_active_concurrent_claim_cannot_be_claimed_again(): void
    {
        DB::table('telegram_update_receipts')->insert([
            'update_id' => 1106, 'status' => TelegramUpdateReceipt::STATUS_PROCESSING,
            'attempt_count' => 1, 'claimed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->webhook($this->startUpdate(1106))->assertServiceUnavailable();
        $this->webhook($this->startUpdate(1106))->assertServiceUnavailable();
        Http::assertNothingSent();
        $this->assertSame(1, (int) DB::table('telegram_update_receipts')->where('update_id', 1106)->value('attempt_count'));
    }

    public function test_stale_worker_cannot_write_response_timestamp_after_worker_b_reclaims(): void
    {
        $update = ['update_id' => 1201, 'type' => 'message', 'chat_id' => 77, 'text' => '/start'];
        $sendCount = 0;
        $workerBResult = null;
        $workerAToken = null;
        $workerBToken = null;
        $sentinel = '2001-01-01 00:00:00';

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        DB::connection()->beforeExecuting(function ($sql) use ($update, &$sendCount, &$workerBResult, &$workerAToken, &$workerBToken, $sentinel): void {
            if (str_contains($sql, 'response_sent_at') && $sendCount === 0) {
                $sendCount++;
                $workerAToken = DB::table('telegram_update_receipts')->where('update_id', 1201)->value('claim_token');
                DB::table('telegram_update_receipts')->where('update_id', 1201)->update(['claimed_at' => now()->subSeconds(61)]);
                $workerBResult = app(\App\Modules\Telegram\Application\TelegramWebhookApplicationService::class)->handle($update);
                $workerBToken = DB::table('telegram_update_receipts')->where('update_id', 1201)->value('claim_token');
                DB::table('telegram_update_receipts')->where('update_id', 1201)->update(['response_sent_at' => $sentinel]);
            }
        });

        $workerAResult = app(\App\Modules\Telegram\Application\TelegramWebhookApplicationService::class)->handle($update);
        $receipt = DB::table('telegram_update_receipts')->where('update_id', 1201)->first();

        $this->assertSame('processed', $workerBResult);
        $this->assertSame('stale', $workerAResult);
        $this->assertNotSame($workerAToken, $workerBToken);
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $receipt->status);
        $this->assertSame($sentinel, $receipt->response_sent_at);
        $this->assertSame(2, (int) $receipt->attempt_count);
        Http::assertSentCount(2);
    }

    public function test_stale_worker_cannot_write_callback_acknowledgement_after_worker_b_reclaims(): void
    {
        $update = ['update_id' => 1202, 'type' => 'callback', 'chat_id' => 77,
            'callback_id' => 'callback-1202', 'callback_data' => 'analytics'];
        $takeoverCount = 0;
        $workerBResult = null;
        $workerAToken = null;
        $workerBToken = null;
        $sentinel = '2001-01-01 00:00:00';

        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        DB::connection()->beforeExecuting(function ($sql) use ($update, &$takeoverCount, &$workerBResult, &$workerAToken, &$workerBToken, $sentinel): void {
            if (str_contains($sql, 'callback_acknowledged_at') && $takeoverCount === 0) {
                $takeoverCount++;
                $workerAToken = DB::table('telegram_update_receipts')->where('update_id', 1202)->value('claim_token');
                DB::table('telegram_update_receipts')->where('update_id', 1202)->update(['claimed_at' => now()->subSeconds(61)]);
                $workerBResult = app(\App\Modules\Telegram\Application\TelegramWebhookApplicationService::class)->handle($update);
                $workerBToken = DB::table('telegram_update_receipts')->where('update_id', 1202)->value('claim_token');
                DB::table('telegram_update_receipts')->where('update_id', 1202)->update(['callback_acknowledged_at' => $sentinel]);
            }
        });

        $workerAResult = app(\App\Modules\Telegram\Application\TelegramWebhookApplicationService::class)->handle($update);
        $receipt = DB::table('telegram_update_receipts')->where('update_id', 1202)->first();

        $this->assertSame('processed', $workerBResult);
        $this->assertSame('stale', $workerAResult);
        $this->assertNotSame($workerAToken, $workerBToken);
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $receipt->status);
        $this->assertSame($sentinel, $receipt->callback_acknowledged_at);
        $this->assertNotNull($receipt->response_sent_at);
        Http::assertSentCount(3);
    }

    public function test_stale_worker_cannot_mark_reclaimed_receipt_failed(): void
    {
        $update = ['update_id' => 1203, 'type' => 'message', 'chat_id' => 77, 'text' => '/start'];
        $sendCount = 0;
        $workerBResult = null;
        $workerAToken = null;
        $workerBToken = null;

        Http::fake(['https://api.telegram.org/*' => Http::sequence()
            ->push(['ok' => false], 500)
            ->push(['ok' => true])]);
        DB::connection()->beforeExecuting(function ($sql, $bindings) use ($update, &$sendCount, &$workerBResult, &$workerAToken, &$workerBToken): void {
            if (in_array('telegram_delivery_failed', $bindings, true) && $sendCount === 0) {
                $sendCount++;
                $workerAToken = DB::table('telegram_update_receipts')->where('update_id', 1203)->value('claim_token');
                DB::table('telegram_update_receipts')->where('update_id', 1203)->update(['claimed_at' => now()->subSeconds(61)]);
                $workerBResult = app(\App\Modules\Telegram\Application\TelegramWebhookApplicationService::class)->handle($update);
                $workerBToken = DB::table('telegram_update_receipts')->where('update_id', 1203)->value('claim_token');
            }
        });

        $workerAResult = app(\App\Modules\Telegram\Application\TelegramWebhookApplicationService::class)->handle($update);
        $receipt = DB::table('telegram_update_receipts')->where('update_id', 1203)->first();

        $this->assertSame('processed', $workerBResult);
        $this->assertSame('failed', $workerAResult);
        $this->assertNotSame($workerAToken, $workerBToken);
        $this->assertSame(TelegramUpdateReceipt::STATUS_PROCESSED, $receipt->status);
        $this->assertNull($receipt->error_category);
        $this->assertSame(2, (int) $receipt->attempt_count);
    }

    public function test_transport_exceptions_and_processing_exceptions_do_not_expose_token_or_update_content(): void
    {
        Http::fake(fn () => throw new ConnectionException('synthetic failure for '.self::TOKEN));
        $response = $this->webhook($this->startUpdate(1107));
        $response->assertServiceUnavailable();
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
        $this->assertSame('telegram_delivery_failed', DB::table('telegram_update_receipts')->where('update_id', 1107)->value('error_category'));

        $sensitive = 'synthetic-private-message-content';
        $injected = false;
        DB::listen(function (QueryExecuted $query) use ($sensitive, &$injected): void {
            if (str_starts_with(strtolower($query->sql), 'select')
                && str_contains(strtolower($query->sql), 'telegram_update_receipts')
                && str_contains(strtolower($query->sql), 'limit 1') && ! $injected) {
                $injected = true;
                throw new RuntimeException($sensitive);
            }
        });
        $response = $this->webhook(['update_id' => 1108, 'message' => [
            'from' => ['id' => 77], 'chat' => ['id' => 77, 'type' => 'private'], 'text' => '/start '.$sensitive,
        ]]);
        $response->assertServiceUnavailable();
        $this->assertStringNotContainsString($sensitive, $response->getContent());
        $this->assertSame('processing_error', DB::table('telegram_update_receipts')->where('update_id', 1108)->value('error_category'));
        $this->assertSame(TelegramUpdateReceipt::STATUS_FAILED, DB::table('telegram_update_receipts')->where('update_id', 1108)->value('status'));
    }

    public function test_oversized_payload_is_rejected_and_secrets_are_not_echoed(): void
    {
        $response = $this->call('POST', '/api/v1/telegram/webhook', [], [], [], [
            'CONTENT_LENGTH' => '70000',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => self::SECRET,
        ], str_repeat('x', 70000));
        $response->assertStatus(413);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertStringNotContainsString(self::TOKEN, $response->getContent());
    }

    private function webhook(array $update)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::SECRET)
            ->postJson('/api/v1/telegram/webhook', $update);
    }

    private function startUpdate(int $id): array
    {
        return ['update_id' => $id, 'message' => ['from' => ['id' => 77], 'chat' => ['id' => 77, 'type' => 'private'], 'text' => '/start']];
    }
}
