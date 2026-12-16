<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Holds, in the browser that asked for it, the token of the challenge of a
 * passkey sign-in.
 *
 * Kept in the browser rather than in the form: an answer made elsewhere and
 * posted from this browser carries no token of this one, so it is refused.
 *
 * @internal Implemented by the bundled adapter.
 */
interface PasskeyLoginTokenPort
{
    /**
     * The token the browser holds, `null` when it holds none or not a valid one.
     */
    public function token(): ?string;

    public function give(string $token, int $expiresAt): void;

    public function forget(): void;
}
