<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Contracts\AccountDirectoryContract;
use LogicException;
use Tests\TestCase;

class AccountDirectoryTransactionRequirementTest extends TestCase
{
    public function test_lock_account_statuses_requires_a_transaction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Account status locks require an open transaction.');

        app(AccountDirectoryContract::class)->lockAccountStatuses([1]);
    }
}
