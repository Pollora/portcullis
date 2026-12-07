<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\LoginStepPort;

/**
 * A browser that keeps the token it is given and remembers where it was sent.
 */
final class FakeLoginStep implements LoginStepPort
{
    public ?string $cookie = null;

    public ?string $sentTo = null;

    public bool $stopped = false;

    /** @var array<int, array{string, int}> */
    public array $trusted = [];

    public function token(): ?string
    {
        return $this->cookie;
    }

    public function giveToken(string $token, int $expiresAt): void
    {
        $this->cookie = $token;
    }

    public function takeTokenBack(): void
    {
        $this->cookie = null;
    }

    public function trustedToken(int $userId): ?string
    {
        return $this->trusted[$userId][0] ?? null;
    }

    public function giveTrustedToken(int $userId, string $token, int $expiresAt): void
    {
        $this->trusted[$userId] = [$token, $expiresAt];
    }

    public function redirect(string $url): never
    {
        $this->sentTo = $url;

        throw new ResponseSent($url);
    }

    public function stop(): never
    {
        $this->stopped = true;

        throw new ResponseSent('stopped');
    }
}
