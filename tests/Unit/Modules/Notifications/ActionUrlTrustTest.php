<?php

namespace Tests\Unit\Modules\Notifications;

use App\Modules\Notifications\Data\AuthenticationEmailMessage;
use App\Modules\Notifications\Data\AuthenticationEmailType;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class ActionUrlTrustTest extends TestCase
{
    private const TRUSTED_URL = 'https://app.example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => self::TRUSTED_URL]);
    }

    public function test_the_configured_origin_is_accepted(): void
    {
        $this->assertAccepted(self::TRUSTED_URL.'/verify-email?token=abc123');
        $this->assertAccepted(self::TRUSTED_URL.'/reset-password#form');
    }

    public function test_an_uppercase_host_is_accepted_case_insensitively(): void
    {
        $this->assertAccepted('https://APP.EXAMPLE.TEST/reset-password');
    }

    public function test_an_explicit_default_port_is_accepted(): void
    {
        $this->assertAccepted('https://app.example.test:443/reset-password');
    }

    public function test_a_different_host_is_rejected(): void
    {
        $this->assertRejected('https://evil.example.test/reset-password');
    }

    public function test_an_unconfigured_subdomain_is_rejected(): void
    {
        $this->assertRejected('https://accounts.app.example.test/reset-password');
    }

    public function test_a_lookalike_host_is_rejected(): void
    {
        $this->assertRejected('https://app.example.test.evil.test/reset-password');
        $this->assertRejected('https://notapp.example.test/reset-password');
    }

    public function test_userinfo_is_rejected(): void
    {
        $this->assertRejected('https://person@app.example.test/reset-password');
        $this->assertRejected('https://person:secret@app.example.test/reset-password');
    }

    public function test_a_protocol_relative_url_is_rejected(): void
    {
        $this->assertRejected('//app.example.test/reset-password');
    }

    public function test_a_relative_path_is_rejected(): void
    {
        $this->assertRejected('/reset-password');
        $this->assertRejected('reset-password');
    }

    public function test_a_non_http_scheme_is_rejected(): void
    {
        foreach (['ftp://app.example.test/reset', 'javascript://app.example.test/%0aalert(1)', 'file://app.example.test/etc/passwd'] as $url) {
            $this->assertRejected($url);
        }
    }

    public function test_a_scheme_mismatch_is_rejected(): void
    {
        $this->assertRejected('http://app.example.test/reset-password');
    }

    public function test_a_port_mismatch_is_rejected(): void
    {
        $this->assertRejected('https://app.example.test:8443/reset-password');
    }

    public function test_carriage_return_line_feed_null_and_control_characters_are_rejected(): void
    {
        foreach ([
            "https://app.example.test/reset\r\nBcc: x@example.test",
            "https://app.example.test/reset\n",
            "https://app.example.test/reset\0",
            "https://app.example.test/reset\tpath",
        ] as $url) {
            $this->assertRejected($url);
        }
    }

    public function test_whitespace_and_backslashes_are_rejected(): void
    {
        $this->assertRejected('https://app.example.test/reset password');
        $this->assertRejected('https://app.example.test\\@evil.example.test/reset');
    }

    public function test_production_requires_https(): void
    {
        $this->inProduction('http://app.example.test', function (): void {
            $this->assertRejected('http://app.example.test/reset-password');
            $this->assertRejected('https://app.example.test/reset-password');
        });
    }

    public function test_production_accepts_the_https_configured_origin(): void
    {
        $this->inProduction('https://app.example.test', function (): void {
            $this->assertAccepted('https://app.example.test/reset-password');
        });
    }

    public function test_a_fragment_is_permitted(): void
    {
        $this->assertAccepted('https://app.example.test/reset-password?token=abc#section-1');
    }

    private function assertAccepted(string $url): void
    {
        $message = $this->message($url);

        $this->assertSame($url, $message->actionUrl);
    }

    private function assertRejected(string $url): void
    {
        try {
            $this->message($url);
            $this->fail("Expected the action URL [{$url}] to be rejected.");
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    private function message(string $url): AuthenticationEmailMessage
    {
        return new AuthenticationEmailMessage(
            type: AuthenticationEmailType::Verification,
            recipient: 'person@example.test',
            actionUrl: $url,
            expiresAt: new DateTimeImmutable('2026-11-15 12:00:00', new DateTimeZone('UTC')),
            correlationId: (string) Str::uuid7(),
        );
    }

    private function inProduction(string $appUrl, Closure $callback): void
    {
        $originalEnvironment = app()->environment();
        $originalUrl = config('app.url');

        app()->detectEnvironment(fn (): string => 'production');
        config(['app.url' => $appUrl]);

        try {
            $callback();
        } finally {
            app()->detectEnvironment(fn (): string => $originalEnvironment);
            config(['app.url' => $originalUrl]);
        }
    }
}
