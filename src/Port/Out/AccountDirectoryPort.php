<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Counts the accounts, without loading them.
 */
interface AccountDirectoryPort
{
    /**
     * @param  list<string>  $roles  Accounts holding one of these roles.
     * @param  bool  $protectedOnly  Count only those with a second factor.
     */
    public function count(array $roles, bool $protectedOnly = false): int;
}
