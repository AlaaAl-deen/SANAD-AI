<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\PendingRegistration;
use App\Modules\Notifications\Contracts\AuthenticationEmailDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class ResendPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_send_does_not_consume_either_immediate_resend_allowance(): void
    {
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldReceive('send')->times(6);
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $pending = PendingRegistration::query()->firstOrFail();
        $originalExpiry = $pending->registration_expires_at->copy();
        $this->assertSame(0, $pending->resend_count, 'Initial delivery is not a resend.');

        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $this->assertSame(1, $pending->fresh()->resend_count, 'First user resend is allowed.');

        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $this->assertSame(2, $pending->fresh()->resend_count, 'Second user resend is allowed.');

        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $this->assertSame(2, $pending->fresh()->resend_count, 'Third resend is held for the six-hour cooldown.');

        $this->travel(6)->hours();
        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $this->assertSame(3, $pending->fresh()->resend_count);
        $this->assertTrue($pending->fresh()->registration_expires_at->equalTo($originalExpiry));

        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $this->assertSame(3, $pending->fresh()->resend_count);

        $this->travel(12)->hours();
        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $this->assertSame(4, $pending->fresh()->resend_count);

        $this->travelTo($originalExpiry);
        $this->post(route('identity.register.store'), ['email' => 'person@example.test']);
        $restarted = PendingRegistration::query()->firstOrFail();
        $this->assertTrue($restarted->created_at->greaterThan($pending->created_at));
        $this->assertSame(0, $restarted->resend_count);
        $this->assertTrue($restarted->registration_expires_at->greaterThan($originalExpiry));
    }

    public function test_failed_queue_acceptance_does_not_delete_pending_registration(): void
    {
        $dispatcher = Mockery::mock(AuthenticationEmailDispatcher::class);
        $dispatcher->shouldReceive('send')->once()->andThrow(new \RuntimeException('queue unavailable'));
        $this->app->instance(AuthenticationEmailDispatcher::class, $dispatcher);

        $this->post(route('identity.register.store'), ['email' => 'person@example.test'])
            ->assertRedirect(route('identity.verification.notice'));

        $this->assertDatabaseHas('pending_registrations', ['email' => 'person@example.test', 'resend_count' => 0]);
    }
}
