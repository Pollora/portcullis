<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\RecoveryCodeHasherPort;
use SensitiveParameter;

/**
 * Hashes the short codes sent by email with a key of the installation.
 *
 * Six digits are quickly tried one by one: without the key, whoever reads the
 * database cannot tell which one was sent. Recovery codes are hashed otherwise,
 * as they must survive a change of keys; these live a few minutes.
 */
final class KeyedCodeHasher implements RecoveryCodeHasherPort
{
    private const string CONTEXT = 'portcullis-email-code';

    public function __construct(#[SensitiveParameter] private readonly string $secret) {}

    public function hash(#[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $code, hash_hmac('sha256', self::CONTEXT, $this->secret));
    }

    public function verify(#[SensitiveParameter] string $code, string $hash): bool
    {
        return hash_equals($hash, $this->hash($code));
    }
}
