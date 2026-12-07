<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\PendingLogin;

/**
 * Keeps the sign-ons waiting for their second factor.
 *
 * Implementations are handed a hash of the token, never the token itself.
 */
interface PendingLoginStorePort
{
    public function save(string $key, PendingLogin $login, int $lifetime): void;

    public function find(string $key): ?PendingLogin;

    /**
     * @return bool Whether this call is the one that removed it.
     */
    public function delete(string $key): bool;
}
