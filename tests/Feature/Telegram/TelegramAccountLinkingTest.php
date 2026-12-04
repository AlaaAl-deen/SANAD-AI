<?php

namespace Tests\Feature\Telegram;

use App\Models\User;
use App\Modules\Telegram\Application\TelegramAccountLinkingService;
use App\Modules\UserManagement\Models\PersonalProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

final class TelegramAccountLinkingTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'synthetic-link-webhook-secret';

    private const BOT_TOKEN = 'synthetic-link-bot-token';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.telegram.webhook_secret' => self::WEBHOOK_SECRET,
            'services.telegram.bot_token' => self::BOT_TOKEN,
            'services.telegram.bot_username' => 'sanad_test_bot',
        ]);
        Http::preventStrayRequests();
    }

    public function test_authenticated_user_creates_shared_otp_and_deep_link_operation(): void
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create(['user_id' => $user->id, 'full_name' => 'Synthetic User', 'date_of_birth' => '1990-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete']);
        $this->actingAs($user)->post(route('telegram.link.start'))->assertRedirect();

        $operation = DB::table('telegram_link_operations')->where('user_id', $user->id)->first();
        $this->assertNotNull($operation);
        $this->assertSame(64, strlen($operation->token_hash));
        $this->assertSame(64, strlen($operation->otp_hash));
        $this->assertSame(0, (int) $operation->attempt_count);
        $this->assertSame(600, strtotime($operation->expires_at) - strtotime($operation->created_at));

        $linkResponse = $this->actingAs($user)->from(route('usermanagement.profile.show'))->post(route('telegram.link.start'));
        $linkResponse->assertRedirect(route('usermanagement.profile.show'));
        $html = $this->actingAs($user)->get(route('usermanagement.profile.show'))->assertOk()->getContent();
        preg_match('/[0-9]{6}/', $html, $otpMatch);
        preg_match('/https:\/\/t\.me\/sanad_test_bot\?start=([A-Za-z0-9_-]{40,})/', $html, $tokenMatch);
        $this->assertSame(6, strlen($otpMatch[0] ?? ''));
        $this->assertNotEmpty($tokenMatch[1] ?? null);
        $this->assertNotSame($tokenMatch[1], $operation->token_hash);
    }

    public function test_deep_link_token_links_the_private_telegram_id_and_cannot_be_reused(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $linking = app(TelegramAccountLinkingService::class);
        $data = $linking->start((int) $user->id);
        preg_match('/\?start=(.+)$/', $data['deep_link'], $matches);
        $token = $matches[1];

        $this->webhook(2001, 9001, '/start '.$token)->assertOk();
        $this->assertDatabaseHas('telegram_accounts', ['user_id' => $user->id, 'telegram_id' => 9001]);
        $this->assertNotNull(DB::table('telegram_link_operations')->where('user_id', $user->id)->value('consumed_at'));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم ربط حسابك في سند بنجاح.')
            && str_contains($request['text'], 'لا توجد ملفات مرضى متاحة')
            && collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all() === ['patients', 'about']);
        $this->webhook(2002, 9002, '/start '.$token)->assertOk();
        $this->assertDatabaseMissing('telegram_accounts', ['telegram_id' => 9002]);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 9002
            && str_contains($request['text'], 'تعذر التحقق من رابط الربط')
            && ! isset($request['reply_markup']));
        Http::assertSentCount(2);
    }

    public function test_manual_otp_links_using_same_pending_operation(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $data = app(TelegramAccountLinkingService::class)->start((int) $user->id);
        $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/D', $data['otp']);

        $this->webhook(2003, 9003, $data['otp'])->assertOk();
        $this->assertTrue(app(TelegramAccountLinkingService::class)->linked((int) $user->id));
        $operation = DB::table('telegram_link_operations')->where('user_id', $user->id)->first();
        $this->assertNotNull($operation->consumed_at);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && str_contains($request['text'], 'تم ربط حسابك في سند بنجاح.')
            && str_contains($request['text'], 'لا توجد ملفات مرضى متاحة')
            && ! str_contains($request['text'], $data['otp'])
            && collect($request['reply_markup']['inline_keyboard'])->flatten(1)->pluck('callback_data')->all() === ['patients', 'about']);
    }

    public function test_manual_otp_attempts_remain_rate_limited(): void
    {
        $user = User::factory()->create();
        $telegramId = 9_003;
        $linking = app(TelegramAccountLinkingService::class);
        $credentials = $linking->start((int) $user->id);
        $invalidOtp = $credentials['otp'] === '000000' ? '000001' : '000000';
        $key = 'telegram-link-otp:'.hash('sha256', (string) $telegramId);
        RateLimiter::clear($key);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertFalse($linking->completeWithOtp($telegramId, $invalidOtp));
        }

        $this->assertSame(5, RateLimiter::attempts($key));
        $this->assertFalse($linking->completeWithOtp($telegramId, $invalidOtp));
        $this->assertSame(5, RateLimiter::attempts($key));
        $this->assertNull(DB::table('telegram_link_operations')->where('user_id', $user->id)->value('consumed_at'));
    }

    public function test_expired_invalid_and_replayed_credentials_fail_safely(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $user = User::factory()->create();
        $linking = app(TelegramAccountLinkingService::class);
        $data = $linking->start((int) $user->id);
        DB::table('telegram_link_operations')->where('user_id', $user->id)->update(['expires_at' => now()->subSecond()]);

        $this->webhook(2010, 9010, '/start '.$data['otp'])->assertOk();
        preg_match('/\?start=(.+)$/', $data['deep_link'], $matches);
        $this->webhook(2011, 9010, '/start '.$matches[1])->assertOk();
        $this->assertFalse($linking->linked((int) $user->id));

        $new = $linking->start((int) $user->id);
        $this->webhook(2012, 9010, '000000')->assertOk();
        $this->assertFalse($linking->linked((int) $user->id));
        $this->assertSame(64, strlen(DB::table('telegram_link_operations')->where('user_id', $user->id)->orderByDesc('id')->value('otp_hash')));
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 9010
            && str_contains($request['text'], 'الرمز غير صالح أو انتهت صلاحيته')
            && ! isset($request['reply_markup']));
    }

    public function test_telegram_identity_cannot_link_to_two_accounts_and_unlink_allows_relink(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true])]);
        $first = User::factory()->create();
        $second = User::factory()->create();
        foreach ([$first, $second] as $account) {
            PersonalProfile::query()->create(['user_id' => $account->id, 'full_name' => 'Synthetic User', 'date_of_birth' => '1990-01-01', 'gender' => 'female', 'profile_completion_status' => 'complete']);
        }
        $linking = app(TelegramAccountLinkingService::class);
        $one = $linking->start((int) $first->id);
        $this->webhook(2020, 9020, $one['otp'])->assertOk();
        $two = $linking->start((int) $second->id);
        $this->webhook(2021, 9020, $two['otp'])->assertOk();
        $this->assertDatabaseHas('telegram_accounts', ['user_id' => $first->id, 'telegram_id' => 9020]);
        $this->assertDatabaseMissing('telegram_accounts', ['user_id' => $second->id]);

        $this->actingAs($first)->delete(route('telegram.link.destroy'))->assertRedirect();
        $relink = $linking->start((int) $second->id);
        $this->webhook(2022, 9020, $relink['otp'])->assertOk();
        $this->assertDatabaseHas('telegram_accounts', ['user_id' => $second->id, 'telegram_id' => 9020]);
    }

    public function test_cancel_and_new_operation_invalidate_prior_credentials(): void
    {
        $user = User::factory()->create();
        $linking = app(TelegramAccountLinkingService::class);
        $old = $linking->start((int) $user->id);
        $linking->cancel((int) $user->id);
        $new = $linking->start((int) $user->id);
        $this->assertNotSame($old['otp'], $new['otp']);
        $this->assertSame(1, DB::table('telegram_link_operations')->where('user_id', $user->id)->whereNotNull('consumed_at')->count());
        $this->assertSame(1, DB::table('telegram_link_operations')->where('user_id', $user->id)->whereNull('consumed_at')->count());
    }

    public function test_unauthenticated_users_cannot_manage_linking(): void
    {
        $this->post(route('telegram.link.start'))->assertRedirect(route('identity.login'));
        $this->post(route('telegram.link.cancel'))->assertRedirect(route('identity.login'));
        $this->delete(route('telegram.link.destroy'))->assertRedirect(route('identity.login'));
        $this->assertSame(0, DB::table('telegram_link_operations')->count());
    }

    private function webhook(int $updateId, int $telegramId, string $text)
    {
        return $this->withHeader('X-Telegram-Bot-Api-Secret-Token', self::WEBHOOK_SECRET)
            ->postJson('/api/v1/telegram/webhook', ['update_id' => $updateId, 'message' => [
                'from' => ['id' => $telegramId],
                'chat' => ['id' => $telegramId, 'type' => 'private'],
                'text' => $text,
            ]]);
    }
}
