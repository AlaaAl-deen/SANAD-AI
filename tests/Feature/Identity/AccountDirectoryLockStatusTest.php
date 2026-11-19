<?php

namespace Tests\Feature\Identity;

use App\Models\User;
use App\Modules\Identity\Contracts\AccountDirectoryContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountDirectoryLockStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_lock_account_statuses_returns_current_persisted_statuses_in_one_transaction(): void
    {
        $active = User::factory()->create(['status' => 'active']);
        $suspended = User::factory()->create(['status' => 'suspended']);

        $statuses = DB::transaction(fn (): array => app(AccountDirectoryContract::class)
            ->lockAccountStatuses([(int) $suspended->id, (int) $active->id, (int) $active->id]));

        $this->assertSame([
            (int) $active->id => 'active',
            (int) $suspended->id => 'suspended',
        ], $statuses);
    }
}
