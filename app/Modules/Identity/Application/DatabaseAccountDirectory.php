<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Contracts\AccountDirectoryContract;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class DatabaseAccountDirectory implements AccountDirectoryContract
{
    public function findActiveAccountIdByEmail(string $email): ?int
    {
        $id = DB::table('users')->where('email', $email)->where('status', 'active')->value('id');

        return $id === null ? null : (int) $id;
    }

    public function registeredEmailForAccount(int $accountId): ?string
    {
        $email = DB::table('users')->where('id', $accountId)->value('email');

        return $email === null ? null : (string) $email;
    }

    public function isActiveAccountId(int $accountId): bool
    {
        return $accountId > 0 && DB::table('users')
            ->where('id', $accountId)
            ->where('status', 'active')
            ->exists();
    }

    public function lockAccountStatuses(array $accountIds): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Account status locks require an open transaction.');
        }

        $ids = array_values(array_unique(array_map(static function (int $accountId): int {
            if ($accountId < 1) {
                throw new InvalidArgumentException('Account IDs must be positive integers.');
            }

            return $accountId;
        }, $accountIds)));
        sort($ids, SORT_NUMERIC);

        if ($ids === []) {
            return [];
        }

        $statuses = [];
        foreach (DB::table('users')
            ->select(['id', 'status'])
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->lockForUpdate()
            ->get() as $account) {
            $statuses[(int) $account->id] = (string) $account->status;
        }

        return $statuses;
    }
}
