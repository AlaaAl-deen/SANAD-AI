<?php

namespace App\Modules\Identity\Contracts;

interface AccountDirectoryContract
{
    public function findActiveAccountIdByEmail(string $email): ?int;

    public function registeredEmailForAccount(int $accountId): ?string;

    public function isActiveAccountId(int $accountId): bool;

    /**
     * Lock the persisted account rows in ascending ID order and return their current statuses.
     * The caller must already be inside the transaction that performs its sensitive operation.
     * Missing IDs are omitted from the result.
     *
     * @param  list<int>  $accountIds
     * @return array<int, string>
     */
    public function lockAccountStatuses(array $accountIds): array;
}
