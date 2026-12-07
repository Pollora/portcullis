<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Exception;

use InvalidArgumentException;

/**
 * A key that cannot be used by an authenticator app.
 *
 * The message never carries the key itself: it ends up in logs.
 */
final class InvalidTotpSecretException extends InvalidArgumentException
{
    public static function notBase32(): self
    {
        return new self('The authenticator key is not valid base32.');
    }

    public static function tooShort(int $minimumBytes): self
    {
        return new self(sprintf('The authenticator key must be at least %d bytes long.', $minimumBytes));
    }
}
