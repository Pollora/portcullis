<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;

/**
 * The second factor settings written as constants or environment variables.
 *
 * Setting `PORTCULLIS_2FA` to false here wins over every other place: it is the
 * way back in for a site nobody can pass the second step of.
 *
 * `PORTCULLIS_2FA_REQUIRE_ROLES` lists role slugs separated by commas. A blank
 * variable counts as unset, as everywhere in the package.
 */
final class EnvironmentTwoFactorSettings implements TwoFactorSettingsLayerPort
{
    public const string ENABLED = 'PORTCULLIS_2FA';

    public const string REQUIRED_ROLES = 'PORTCULLIS_2FA_REQUIRE_ROLES';

    public const string GRACE_DAYS = 'PORTCULLIS_2FA_GRACE_DAYS';

    public const string METHODS = 'PORTCULLIS_2FA_METHODS';

    public const string TRUSTED_DAYS = 'PORTCULLIS_2FA_TRUSTED_DAYS';

    public const string PASSWORDLESS = 'PORTCULLIS_PASSWORDLESS';

    public function __construct(private readonly EnvironmentReader $reader = new EnvironmentReader) {}

    public function source(): SettingSource
    {
        return SettingSource::Environment;
    }

    /**
     * @return array<string, bool|int|string|null>
     */
    public function section(): array
    {
        return [
            'enabled' => $this->reader->raw(self::ENABLED),
            'require_roles' => $this->reader->raw(self::REQUIRED_ROLES),
            'grace_days' => $this->reader->raw(self::GRACE_DAYS),
            'methods' => $this->reader->raw(self::METHODS),
            'trusted_devices_days' => $this->reader->raw(self::TRUSTED_DAYS),
            'passwordless' => $this->reader->raw(self::PASSWORDLESS),
        ];
    }
}
