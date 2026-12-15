<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Tests\Support;

use Pollora\Portcullis\Port\Out\PasskeyLoginTokenPort;

/**
 * A browser that keeps the token it is given.
 */
final class FakePasskeyLoginToken implements PasskeyLoginTokenPort
{
    public ?string $cookie = null;

    public function token(): ?string
    {
        return $this->cookie;
    }

    public function give(string $token, int $expiresAt): void
    {
        $this->cookie = $token;
    }

    public function forget(): void
    {
        $this->cookie = null;
    }
}
