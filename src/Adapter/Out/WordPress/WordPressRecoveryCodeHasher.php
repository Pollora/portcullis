<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\RecoveryCodeHasherPort;
use SensitiveParameter;

/**
 * Hashes recovery codes the way WordPress hashes passwords.
 *
 * It does not depend on the keys of the installation, and it is how the
 * Two-Factor plugin hashes its backup codes: those can be taken over as they are.
 */
final class WordPressRecoveryCodeHasher implements RecoveryCodeHasherPort
{
    public function hash(#[SensitiveParameter] string $code): string
    {
        return wp_hash_password($code);
    }

    public function verify(#[SensitiveParameter] string $code, string $hash): bool
    {
        return wp_check_password($code, $hash);
    }
}
