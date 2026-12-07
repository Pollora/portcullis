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
