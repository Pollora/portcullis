<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Exception;

use RuntimeException;

/**
 * A stored authenticator key that this installation cannot read.
 *
 * Typical after a database was copied to an installation with other keys, or
 * after the keys were rotated. The second factor then refuses: recovery codes
 * and `wp portcullis 2fa reset` are the ways back.
 */
final class UndecryptableSecretException extends RuntimeException
{
    public static function create(): self
    {
        return new self('The authenticator key cannot be decrypted with the keys of this installation.');
    }
}
