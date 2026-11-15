<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\PendingRegistration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PendingRegistrationScheduleTest extends TestCase
{
    use RefreshDatabase;

    public function test_cleanup_command_removes_only_expired_pending_records(): void
    {
        PendingRegistration::query()->create([
            'email' => 'expired@example.test',
            'registration_expires_at' => now()->subSecond(),
        ]);
        PendingRegistration::query()->create([
            'email' => 'valid@example.test',
            'registration_expires_at' => now()->addHour(),
        ]);

        $this->artisan('identity:purge-expired-pending-registrations')->assertSuccessful();

        $this->assertDatabaseMissing('pending_registrations', ['email' => 'expired@example.test']);
        $this->assertDatabaseHas('pending_registrations', ['email' => 'valid@example.test']);
    }
}
