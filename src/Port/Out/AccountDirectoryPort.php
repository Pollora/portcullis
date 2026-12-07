<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\PendingAccount;

/**
 * Looks the accounts up. "Without a second factor" means the same in both methods.
 */
interface AccountDirectoryPort
{
    /**
     * @param  list<string>  $roles  Accounts holding one of these roles.
     * @param  bool  $protectedOnly  Count only those with a second factor.
     */
    public function count(array $roles, bool $protectedOnly = false): int;

    /**
     * @param  list<string>  $roles  Accounts holding one of these roles.
     * @param  int  $limit  At most this many.
     * @param  int|null  $remindedBefore  Leave out those reminded after this time.
     * @return list<PendingAccount> Those without a second factor, by login.
     */
    public function unprotected(array $roles, int $limit, ?int $remindedBefore = null): array;
}
