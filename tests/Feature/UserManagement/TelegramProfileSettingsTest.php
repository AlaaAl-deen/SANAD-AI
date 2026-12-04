<?php

namespace Tests\Feature\UserManagement;

use App\Models\User;
use App\Modules\Telegram\Application\TelegramAccountLinkingService;
use App\Modules\UserManagement\Models\PersonalProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TelegramProfileSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_username' => 'sanad_test_bot']);
        Http::preventStrayRequests();
        $this->withoutVite();
    }

    public function test_unlinked_profile_shows_linking_action_and_not_linked_state(): void
    {
        $user = $this->userWithProfile();

        $this->actingAs($user)->get(route('usermanagement.profile.show'))
            ->assertOk()
            ->assertSee('غير مرتبط')
            ->assertSee('اربط حسابك لاستخدام بوت سند')
            ->assertSee(route('telegram.link.start'))
            ->assertSee('إنشاء بيانات الربط');
    }

    public function test_pending_operation_shows_otp_deep_link_and_exact_expiration_time(): void
    {
        $user = $this->userWithProfile();
        $profileUrl = route('usermanagement.profile.show');

        $this->actingAs($user)->from($profileUrl)->post(route('telegram.link.start'))
            ->assertRedirect($profileUrl);
        $html = $this->actingAs($user)->get($profileUrl)->assertOk()->getContent();
        $expiration = DB::table('telegram_link_operations')->where('user_id', $user->id)->value('expires_at');
        $expirationText = CarbonImmutable::parse($expiration, config('app.timezone'))->format('Y-m-d H:i T');

        $this->assertStringContainsString('بانتظار الربط', $html);
        $this->assertStringContainsString('رمز التحقق', $html);
        $this->assertMatchesRegularExpression('/<strong dir="ltr" class="telegram-link-otp">[0-9]{6}<\/strong>/', $html);
        $this->assertStringContainsString('href="https://t.me/sanad_test_bot?start=', $html);
        $this->assertStringContainsString('data-telegram-link-copy', $html);
        $this->assertStringContainsString('dir="ltr" readonly value="https://t.me/sanad_test_bot?start=', $html);
        $this->assertStringContainsString('<time dir="ltr"', $html);
        $this->assertStringContainsString($expirationText, $html);
        $this->assertStringContainsString(route('telegram.link.cancel'), $html);
    }

    public function test_expired_operation_hides_old_credentials_and_can_be_reissued(): void
    {
        $user = $this->userWithProfile();
        $linking = app(TelegramAccountLinkingService::class);
        $oldCredentials = $linking->start((int) $user->id);
        DB::table('telegram_link_operations')->where('user_id', $user->id)
            ->whereNull('consumed_at')->update(['expires_at' => now()->subSecond()]);

        $this->actingAs($user)->get(route('usermanagement.profile.show'))
            ->assertOk()
            ->assertSee('انتهت صلاحية رمز ورابط الربط')
            ->assertSee('إنشاء بيانات ربط جديدة')
            ->assertDontSee($oldCredentials['otp'])
            ->assertDontSee($oldCredentials['deep_link']);

        $profileUrl = route('usermanagement.profile.show');
        $this->from($profileUrl)->post(route('telegram.link.start'))->assertRedirect($profileUrl);
        $this->actingAs($user)->get($profileUrl)->assertOk()->assertSee('بانتظار الربط');

        $operations = DB::table('telegram_link_operations')->where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(2, $operations);
        $this->assertNotNull($operations[0]->consumed_at);
        $this->assertNull($operations[1]->consumed_at);
        $this->assertGreaterThan(now()->timestamp, strtotime($operations[1]->expires_at));
    }

    public function test_reissued_credentials_are_displayed_after_the_previous_operation_expires(): void
    {
        $user = $this->userWithProfile();
        $profileUrl = route('usermanagement.profile.show');

        $initialPost = $this->actingAs($user)->from($profileUrl)->post(route('telegram.link.start'));
        $initialPost->assertRedirect($profileUrl);
        $initialHtml = $this->get($profileUrl)->assertOk()->getContent();
        preg_match('/<strong dir="ltr" class="telegram-link-otp">([0-9]{6})<\/strong>/', $initialHtml, $oldOtpMatch);
        preg_match('/https:\/\/t\.me\/sanad_test_bot\?start=([A-Za-z0-9_-]+)/', $initialHtml, $oldTokenMatch);
        $this->assertNotEmpty($oldOtpMatch[1] ?? null);
        $this->assertNotEmpty($oldTokenMatch[1] ?? null);
        $oldOtp = $oldOtpMatch[1];
        $oldDeepLink = 'https://t.me/sanad_test_bot?start='.$oldTokenMatch[1];

        $this->travel(11)->minutes();

        $reissuePost = $this->from($profileUrl)->post(route('telegram.link.start'));
        $reissuePost->assertRedirect($profileUrl);
        $reissuedFlash = session()->get('telegram_link');
        $jsonRestoredFlash = json_decode(json_encode($reissuedFlash, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsString($jsonRestoredFlash['expires_at'] ?? null);
        $this->assertSame(
            CarbonImmutable::parse($newOperationExpiry = DB::table('telegram_link_operations')->where('user_id', $user->id)->orderByDesc('id')->value('expires_at'), config('app.timezone'))->getTimestamp(),
            CarbonImmutable::parse($jsonRestoredFlash['expires_at'])->getTimestamp(),
        );
        $this->withSession(['telegram_link' => $jsonRestoredFlash]);
        $newHtml = $this->get($profileUrl)->assertOk()->getContent();
        preg_match('/<strong dir="ltr" class="telegram-link-otp">([0-9]{6})<\/strong>/', $newHtml, $newOtpMatch);
        preg_match('/https:\/\/t\.me\/sanad_test_bot\?start=([A-Za-z0-9_-]+)/', $newHtml, $newTokenMatch);
        $this->assertNotEmpty($newOtpMatch[1] ?? null);
        $this->assertNotEmpty($newTokenMatch[1] ?? null);
        $newOtp = $newOtpMatch[1];
        $newDeepLink = 'https://t.me/sanad_test_bot?start='.$newTokenMatch[1];

        $this->assertNotSame($oldOtp, $newOtp);
        $this->assertNotSame($oldDeepLink, $newDeepLink);
        $this->assertStringNotContainsString($oldOtp, $newHtml);
        $this->assertStringNotContainsString($oldDeepLink, $newHtml);

        $newOperation = DB::table('telegram_link_operations')->where('user_id', $user->id)->orderByDesc('id')->first();
        $this->assertNotNull($newOperation);
        $this->assertNull($newOperation->consumed_at);
        $newExpirationText = CarbonImmutable::parse($newOperation->expires_at, config('app.timezone'))->format('Y-m-d H:i T');
        $this->assertStringContainsString($newExpirationText, $newHtml);
    }

    public function test_invalid_serialized_expiry_does_not_display_linking_credentials(): void
    {
        $user = $this->userWithProfile();
        $credentials = app(TelegramAccountLinkingService::class)->start((int) $user->id);

        $this->withSession(['telegram_link' => [
            'otp' => $credentials['otp'],
            'deep_link' => $credentials['deep_link'],
            'expires_at' => 'not-a-valid-serialized-date',
        ]]);

        $html = $this->actingAs($user)->get(route('usermanagement.profile.show'))->assertOk()->getContent();
        $this->assertStringContainsString('لا يمكن عرض الرمز والرابط مرة أخرى', $html);
        $this->assertStringNotContainsString($credentials['otp'], $html);
        $this->assertStringNotContainsString($credentials['deep_link'], $html);
    }

    public function test_linked_profile_state_and_existing_unlink_action_work(): void
    {
        $user = $this->userWithProfile();
        $telegramId = 7_765_544;
        $credentials = app(TelegramAccountLinkingService::class)->start((int) $user->id);
        $this->assertTrue(app(TelegramAccountLinkingService::class)->completeWithOtp($telegramId, $credentials['otp']));

        $profileUrl = route('usermanagement.profile.show');
        $this->actingAs($user)->get($profileUrl)->assertOk()
            ->assertSee('مرتبط')
            ->assertSee('حسابك مرتبط ببوت سند')
            ->assertSee(route('telegram.link.destroy'))
            ->assertSee('إلغاء ربط تيليجرام');

        $this->from($profileUrl)->delete(route('telegram.link.destroy'))->assertRedirect($profileUrl);
        $this->assertDatabaseMissing('telegram_accounts', ['user_id' => $user->id, 'telegram_id' => $telegramId]);
        $this->get($profileUrl)->assertOk()->assertSee('غير مرتبط');
    }

    private function userWithProfile(): User
    {
        $user = User::factory()->create();
        PersonalProfile::query()->create([
            'user_id' => $user->id,
            'full_name' => 'Synthetic Profile Owner',
            'date_of_birth' => '1990-01-01',
            'gender' => 'female',
            'profile_completion_status' => 'complete',
        ]);

        return $user;
    }
}
