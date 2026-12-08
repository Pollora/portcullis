<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Model;

use SensitiveParameter;

/**
 * What the Two Factor plugin asks of an account.
 */
final readonly class LegacyFactor
{
    /**
     * @param  bool  $app  Whether it asks the code of an authenticator app.
     * @param  bool  $email  Whether it sends codes by email.
     * @param  string  $key  The authenticator key, base32, empty when there is none.
     * @param  int  $lastUsedAt  Time of the last code accepted from the app, 0 when unknown.
     * @param  list<string>  $recoveryCodeHashes  Its backup codes still usable.
     */
    public function __construct(
        public bool $app = false,
        public bool $email = false,
        #[SensitiveParameter]
        public string $key = '',
        public int $lastUsedAt = 0,
        public array $recoveryCodeHashes = [],
    ) {}
}
