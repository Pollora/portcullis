<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Hears that an account gave up the method that gives codes and keeps its
 * passkeys. An implementation must not throw.
 *
 * @internal Implemented by the bundled events. {@see SecondFactorEventsPort} is
 *           kept as it was published.
 */
interface CodeMethodEventsPort
{
    /**
     * @param  string  $method  `totp`, `email` or `added`: what was taken away.
     */
    public function codeMethodRemoved(int $userId, string $method): void;
}
