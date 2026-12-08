<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Exception\MissingEncryptionKeyException;
use Pollora\Portcullis\Domain\Exception\UndecryptableSecretException;

/**
 * Encrypts authenticator keys before they are stored.
 *
 * The account is part of what is authenticated: a value copied from one account
 * to another does not open.
 */
interface SecretCipherPort
{
    /**
     * @throws MissingEncryptionKeyException
     */
    public function seal(string $plain, int $userId): string;

    /**
     * @throws MissingEncryptionKeyException
     * @throws UndecryptableSecretException
     */
    public function open(string $sealed, int $userId): string;
}
