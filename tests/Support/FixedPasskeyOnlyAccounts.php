<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\PasskeyOnlyAccountsPort;

/**
 * Accounts of passkeys alone the test names, counting how often it is asked.
 */
final class FixedPasskeyOnlyAccounts implements PasskeyOnlyAccountsPort
{
    public int $asked = 0;

    /**
     * @param  list<string>  $logins  Every account of passkeys alone, in order.
     */
    public function __construct(public array $logins = []) {}

    public function passkeyOnlyLogins(int $limit): array
    {
        $this->asked++;

        return array_slice($this->logins, 0, $limit);
    }

    public function countPasskeyOnly(): int
    {
        $this->asked++;

        return count($this->logins);
    }
}
