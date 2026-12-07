<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;

/**
 * The second factor settings saved in the database.
 *
 * Network-wide on a multisite: the sign-on is shared by the sites, so one of
 * them asking for less would let an account skip the step for all of them.
 */
final class StoredTwoFactorSettings implements TwoFactorSettingsLayerPort
{
    public const string OPTION = 'portcullis_two_factor';

    public function source(): SettingSource
    {
        return SettingSource::Database;
    }

    public function section(): mixed
    {
        $stored = get_site_option(self::OPTION, null);

        return $stored === false ? null : $stored;
    }
}
