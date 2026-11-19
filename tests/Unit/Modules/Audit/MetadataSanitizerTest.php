<?php

namespace Tests\Unit\Modules\Audit;

use App\Modules\Audit\Services\MetadataSanitizer;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class MetadataSanitizerTest extends TestCase
{
    private MetadataSanitizer $sanitizer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sanitizer = new MetadataSanitizer;
    }

    public function test_allowed_scalar_keys_are_retained(): void
    {
        $metadata = [
            'component' => 'auth',
            'reason_code' => 'invalid_credentials',
            'duration_ms' => 12,
            'retention_days' => 60.5,
            'request_method' => 'POST',
            'hold_id' => null,
        ];

        $this->assertSame($metadata, $this->sanitizer->sanitize($metadata));
    }

    public function test_reason_code_is_not_dropped_by_the_denylist(): void
    {
        $this->assertSame(
            ['reason_code' => 'policy_hold'],
            $this->sanitizer->sanitize(['reason_code' => 'policy_hold']),
        );
    }

    public function test_unknown_keys_are_dropped(): void
    {
        $result = $this->sanitizer->sanitize([
            'component' => 'auth',
            'unknown_key' => 'value',
            'raw_email' => 'person@example.test',
        ]);

        $this->assertSame(['component' => 'auth'], $result);
    }

    public function test_the_denylist_is_case_insensitive_for_allowed_keys(): void
    {
        config(['audit.metadata.allowed_keys' => ['password', 'Email', 'Token', 'component']]);

        $result = $this->sanitizer->sanitize([
            'password' => 'secret-value',
            'Email' => 'person@example.test',
            'Token' => 'abc',
            'component' => 'auth',
        ]);

        $this->assertSame(['component' => 'auth'], $result);
    }

    public function test_nested_arrays_and_objects_are_dropped(): void
    {
        $result = $this->sanitizer->sanitize([
            'component' => ['nested' => 'value'],
            'reason_code' => new \stdClass,
            'request_path' => '/login',
        ]);

        $this->assertSame(['request_path' => '/login'], $result);
    }

    public function test_long_strings_are_dropped(): void
    {
        $result = $this->sanitizer->sanitize([
            'component' => str_repeat('a', 501),
            'request_path' => '/'.str_repeat('b', 499),
        ]);

        $this->assertSame(['request_path' => '/'.str_repeat('b', 499)], $result);
    }

    public function test_metadata_is_capped_at_twenty_keys(): void
    {
        $keys = [];

        for ($i = 0; $i < 22; $i++) {
            $keys[] = "safe_key_{$i}";
        }

        config(['audit.metadata.allowed_keys' => $keys]);

        $metadata = [];

        foreach ($keys as $key) {
            $metadata[$key] = 'value';
        }

        $result = $this->sanitizer->sanitize($metadata);

        $this->assertCount(20, $result);
        $this->assertSame(array_slice($keys, 0, 20), array_keys($result));
    }

    public function test_metadata_over_eight_kilobytes_is_dropped(): void
    {
        $keys = [];

        for ($i = 0; $i < 20; $i++) {
            $keys[] = "safe_key_{$i}";
        }

        config(['audit.metadata.allowed_keys' => $keys]);

        $metadata = [];

        foreach ($keys as $key) {
            $metadata[$key] = str_repeat('x', 500);
        }

        $this->assertSame([], $this->sanitizer->sanitize($metadata));
    }

    public function test_dropped_field_diagnostics_do_not_include_keys_or_values(): void
    {
        Log::spy();

        $this->sanitizer->sanitize([
            'component' => 'auth',
            'password' => 'do-not-log-this-value',
        ]);

        Log::shouldHaveReceived('debug')
            ->once()
            ->withArgs(function (string $message, array $context): bool {
                return $message === 'audit.metadata.fields_dropped'
                    && $context['count'] === 1
                    && ! str_contains(json_encode($context), 'password')
                    && ! str_contains(json_encode($context), 'do-not-log-this-value');
            });

        $this->addToAssertionCount(1);
    }

    public function test_empty_metadata_returns_an_empty_array(): void
    {
        $this->assertSame([], $this->sanitizer->sanitize([]));
    }

    public function test_null_and_boolean_values_are_retained(): void
    {
        $this->assertSame(
            ['hold_id' => null],
            $this->sanitizer->sanitize(['hold_id' => null, 'status_to' => true]),
        );
    }

    public function test_sensitive_free_text_in_an_allowlisted_field_is_dropped(): void
    {
        $this->assertSame([], $this->sanitizer->sanitize([
            'reason_code' => 'diagnosis type 2 diabetes',
            'component' => 'person@example.test',
            'request_path' => '/patients/7?token=secret',
        ]));
    }

    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }
}
