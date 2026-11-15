<?php

namespace Tests\Unit\Modules\Audit;

use App\Modules\Audit\Contracts\AttemptedIdentityHasher;
use App\Modules\Audit\Providers\AuditServiceProvider;
use App\Modules\Audit\Services\HmacAttemptedIdentityHasher;
use RuntimeException;
use Tests\TestCase;

class AttemptedIdentityHasherTest extends TestCase
{
    public function test_the_contract_resolves_to_the_internal_implementation(): void
    {
        $this->assertInstanceOf(HmacAttemptedIdentityHasher::class, app(AttemptedIdentityHasher::class));
    }

    public function test_it_matches_a_known_hmac_sha256_vector(): void
    {
        $identity = 'User@Example.com';
        $expected = hash_hmac('sha256', $identity, (string) config('audit.identity_hmac_key'));

        $digest = app(AttemptedIdentityHasher::class)->hash($identity);

        $this->assertSame($expected, $digest);
        $this->assertSame(64, strlen($digest));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $digest);
    }

    public function test_it_is_case_and_whitespace_sensitive(): void
    {
        $hasher = app(AttemptedIdentityHasher::class);

        $this->assertNotSame($hasher->hash('user@example.com'), $hasher->hash('User@Example.com'));
        $this->assertNotSame($hasher->hash('user@example.com'), $hasher->hash(' user@example.com'));
        $this->assertNotSame($hasher->hash('user@example.com'), $hasher->hash('user@example.com '));
    }

    public function test_matches_returns_true_for_a_matching_identity_and_false_otherwise(): void
    {
        $hasher = app(AttemptedIdentityHasher::class);
        $digest = $hasher->hash('person@example.test');

        $this->assertTrue($hasher->matches('person@example.test', $digest));
        $this->assertFalse($hasher->matches('other@example.test', $digest));
        $this->assertFalse($hasher->matches('person@example.test', strtoupper($digest)));
        $this->assertFalse($hasher->matches('person@example.test', 'not-a-digest'));
    }

    public function test_a_missing_key_fails_closed_without_exposing_it(): void
    {
        config(['audit.identity_hmac_key' => null]);

        try {
            app(AttemptedIdentityHasher::class)->hash('person@example.test');
            $this->fail('Expected a missing key to fail closed.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString('person@example.test', $exception->getMessage());
        }
    }

    public function test_a_short_key_fails_closed_without_exposing_it(): void
    {
        $shortKey = 'too-short-key';
        config(['audit.identity_hmac_key' => $shortKey]);

        try {
            app(AttemptedIdentityHasher::class)->matches('person@example.test', str_repeat('a', 64));
            $this->fail('Expected a short key to fail closed.');
        } catch (RuntimeException $exception) {
            $this->assertStringNotContainsString($shortKey, $exception->getMessage());
        }
    }

    public function test_readiness_rejects_a_key_that_reuses_the_application_key(): void
    {
        $sameKey = str_repeat('s', 32);
        config(['app.key' => $sameKey, 'audit.identity_hmac_key' => $sameKey]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must be distinct from APP_KEY');

        HmacAttemptedIdentityHasher::assertConfigured();
    }

    public function test_readiness_accepts_a_separate_key_of_at_least_32_characters(): void
    {
        config(['audit.identity_hmac_key' => str_repeat('r', 32)]);

        HmacAttemptedIdentityHasher::assertConfigured();

        $this->assertTrue(true);
    }

    public function test_audit_provider_rejects_missing_key_during_boot(): void
    {
        config(['audit.identity_hmac_key' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIT_IDENTITY_HMAC_KEY must be configured');

        (new AuditServiceProvider($this->app))->boot();
    }

    public function test_a_test_double_implementing_only_the_contract_is_accepted(): void
    {
        $double = new class implements AttemptedIdentityHasher
        {
            public function hash(string $submittedIdentity): string
            {
                return str_repeat('b', 64);
            }

            public function matches(string $submittedIdentity, string $storedHmac): bool
            {
                return $storedHmac === str_repeat('b', 64);
            }
        };

        $this->app->instance(AttemptedIdentityHasher::class, $double);

        $resolved = app(AttemptedIdentityHasher::class);

        $this->assertSame($double, $resolved);
        $this->assertTrue($resolved->matches('anything', $resolved->hash('anything')));
    }
}
