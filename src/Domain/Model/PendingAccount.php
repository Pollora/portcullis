<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

/**
 * An account concerned by the second factor that has none.
 */
final readonly class PendingAccount
{
    /**
     * @param  list<string>  $roles  Roles of the account.
     */
    public function __construct(
        public int $id,
        public string $name,
        public string $login,
        public array $roles,
    ) {}
}
