<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Exception;

use RuntimeException;

/**
 * Passkeys must stay on: some accounts sign in with passkeys alone, and a
 * recovery code would be all they had left.
 */
final class PasskeysStillNeededException extends RuntimeException
{
    /**
     * @param  list<string>  $accounts  Logins of some of the accounts.
     * @param  int  $harmed  How many accounts sign in with passkeys alone.
     */
    public function __construct(
        public readonly array $accounts,
        public readonly int $harmed,
    ) {
        parent::__construct(sprintf('Refused change of the two-factor policy: %d accounts sign in with passkeys alone', $harmed));
    }
}
