<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\PasswordlessSettingPort;

/**
 * Signing in with a passkey alone, as the settings layers say: a constant or an
 * environment variable first, then the configuration file, then the database.
 */
final readonly class PasswordlessFromPolicy implements PasswordlessSettingPort
{
    public function __construct(private ResolveTwoFactorPolicy $policy) {}

    public function enabled(): bool
    {
        return $this->policy->resolve()->passwordless;
    }
}
