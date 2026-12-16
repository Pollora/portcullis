<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

use SensitiveParameter;

/**
 * What an answer says about who is signing in, before its signature is checked:
 * the account its handle points at, the key of that account it names, and the
 * challenge it was asked to sign.
 *
 * Nothing here proves anything yet.
 */
final readonly class PasskeyClaim
{
    public function __construct(
        public int $userId,
        public Passkey $key,
        #[SensitiveParameter] public string $challenge,
    ) {}
}
