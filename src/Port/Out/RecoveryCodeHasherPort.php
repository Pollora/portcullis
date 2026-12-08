<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

/**
 * Hashes recovery codes.
 *
 * The hash must not depend on the keys of the installation: recovery codes are
 * what is left when those change.
 */
interface RecoveryCodeHasherPort
{
    public function hash(string $code): string;

    public function verify(string $code, string $hash): bool;
}
