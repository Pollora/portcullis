<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Port\Out\PasswordlessSettingPort;

/**
 * Reads the switch from a PHP constant, falling back to the environment, as the
 * other settings do. Off unless it says otherwise.
 */
final class EnvironmentPasswordlessSetting implements PasswordlessSettingPort
{
    public const string KEY = 'PORTCULLIS_PASSWORDLESS';

    public function enabled(): bool
    {
        $value = defined(self::KEY) ? constant(self::KEY) : ($_ENV[self::KEY] ?? $_SERVER[self::KEY] ?? getenv(self::KEY));

        return match (true) {
            is_bool($value) => $value,
            is_string($value) => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => false,
        };
    }
}
