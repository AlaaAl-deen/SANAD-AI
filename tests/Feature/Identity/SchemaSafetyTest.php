<?php

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SchemaSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_migration_refuses_to_guess_existing_account_status(): void
    {
        Schema::table('users', function ($table): void {
            $table->dropIndex(['status']);
            $table->dropColumn('status');
        });
        DB::table('users')->insert([
            'name' => 'Existing account',
            'email' => 'existing@example.test',
            'password' => 'already-hashed-value',
        ]);
        $migration = require database_path('migrations/2026_11_15_000002_add_status_to_users_table.php');

        try {
            $migration->up();
            $this->fail('The migration must not assign a status to existing accounts.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('without an approved backfill', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('users', 'status'));
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_name_migration_rollback_refuses_to_make_a_null_name_required(): void
    {
        DB::table('users')->insert([
            'name' => null,
            'email' => 'nameless@example.test',
            'password' => 'already-hashed-value',
            'status' => 'active',
        ]);
        $migration = require database_path('migrations/2026_11_15_000001_make_user_name_nullable.php');

        try {
            $migration->down();
            $this->fail('The rollback must protect existing null name values.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('while a user has no name', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('users')->whereNull('name')->count());
    }

    public function test_pending_registration_rollback_refuses_to_delete_live_state(): void
    {
        DB::table('pending_registrations')->insert([
            'email' => 'pending@example.test',
            'registration_expires_at' => now()->addHour(),
        ]);
        $migration = require database_path('migrations/2026_11_15_000003_create_pending_registrations_table.php');

        try {
            $migration->down();
            $this->fail('The rollback must protect pending registration state.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('registration state exists', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('pending_registrations'));
        $this->assertSame(1, DB::table('pending_registrations')->count());
    }
}
