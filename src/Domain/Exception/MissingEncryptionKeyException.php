<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Domain\Exception;

use RuntimeException;

/**
 * Nothing secret to encrypt authenticator keys with.
 */
final class MissingEncryptionKeyException extends RuntimeException
{
    public static function create(): self
    {
        return new self('Authenticator keys cannot be encrypted: define PORTCULLIS_SECRET (at least 32 bytes) or the WordPress keys and salts.');
    }
}
