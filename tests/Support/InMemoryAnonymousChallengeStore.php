<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Closure;
use Pollora\Portcullis\Port\Out\AnonymousChallengeStorePort;

final class InMemoryAnonymousChallengeStore implements AnonymousChallengeStorePort
{
    /** @var array<string, string> */
    public array $values = [];

    /** @var array<string, int> Lifetime each value was kept for. */
    public array $lifetimes = [];

    /** Runs as a concurrent request would, just before a value is taken. */
    public ?Closure $beforeTake = null;

    public function save(string $key, string $value, int $lifetime): void
    {
        $this->values[$key] = $value;
        $this->lifetimes[$key] = $lifetime;
    }

    public function take(string $key): ?string
    {
        ($this->beforeTake ?? static fn (): null => null)();
        $value = $this->values[$key] ?? null;
        unset($this->values[$key]);

        return $value;
    }
}
