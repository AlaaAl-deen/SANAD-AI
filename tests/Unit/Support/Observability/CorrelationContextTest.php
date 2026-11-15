<?php

namespace Tests\Unit\Support\Observability;

use App\Support\Observability\CorrelationContext;
use Illuminate\Support\Str;
use Tests\TestCase;

class CorrelationContextTest extends TestCase
{
    public function test_it_starts_empty_and_generates_a_uuid_v7_lazily(): void
    {
        $context = new CorrelationContext;

        $this->assertNull($context->current());

        $id = $context->id();

        $this->assertTrue(Str::isUuid($id));
        $this->assertSame('7', substr($id, 14, 1));
        $this->assertSame($id, $context->id());
    }

    public function test_it_generates_unique_identifiers(): void
    {
        $context = new CorrelationContext;

        $ids = [];

        for ($i = 0; $i < 100; $i++) {
            $context->forget();
            $ids[] = $context->id();
        }

        $this->assertCount(100, array_unique($ids));
    }

    public function test_set_and_forget_manage_the_current_context(): void
    {
        $context = new CorrelationContext;
        $id = (string) Str::uuid7();

        $context->set($id);
        $this->assertSame($id, $context->current());

        $context->forget();
        $this->assertNull($context->current());
    }

    public function test_run_restores_the_previous_context_and_returns_the_result(): void
    {
        $context = new CorrelationContext;
        $outer = (string) Str::uuid7();
        $inner = (string) Str::uuid7();

        $context->set($outer);

        $result = $context->run($inner, function () use ($context, $inner): string {
            $this->assertSame($inner, $context->current());

            return 'result';
        });

        $this->assertSame('result', $result);
        $this->assertSame($outer, $context->current());
    }

    public function test_run_restores_null_when_no_previous_context_existed(): void
    {
        $context = new CorrelationContext;
        $inner = (string) Str::uuid7();

        $context->run($inner, fn () => $context->current());

        $this->assertNull($context->current());
    }

    public function test_run_restores_the_previous_context_when_the_callback_throws(): void
    {
        $context = new CorrelationContext;
        $outer = (string) Str::uuid7();

        $context->set($outer);

        try {
            $context->run((string) Str::uuid7(), fn () => throw new \RuntimeException('failure'));
        } catch (\RuntimeException) {
            // Expected.
        }

        $this->assertSame($outer, $context->current());
    }
}
