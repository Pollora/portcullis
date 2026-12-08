<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Closure;
use Pollora\Portcullis\Domain\Model\PendingLogin;
use Pollora\Portcullis\Port\Out\PendingLoginStorePort;

final class InMemoryPendingLoginStore implements PendingLoginStorePort
{
    /** @var array<string, PendingLogin> */
    public array $logins = [];

    /** Runs as a concurrent request would, just before a removal. */
    public ?Closure $beforeDelete = null;

    public function save(string $key, PendingLogin $login, int $lifetime): void
    {
        $this->logins[$key] = $login;
    }

    public function find(string $key): ?PendingLogin
    {
        return $this->logins[$key] ?? null;
    }

    public function delete(string $key): bool
    {
        ($this->beforeDelete ?? static fn (): null => null)();
        $existed = isset($this->logins[$key]);
        unset($this->logins[$key]);

        return $existed;
    }
}
