<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Adapter\Out\WordPress;

use Pollora\Portcullis\Domain\Model\SettingSource;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsLayerPort;
use Pollora\Portcullis\Port\Out\TwoFactorSettingsWriterPort;

/**
 * The second factor settings saved in the database.
 *
 * Network-wide on a multisite: the sign-on is shared by the sites, so one of
 * them asking for less would let an account skip the step for all of them.
 */
final class StoredTwoFactorSettings implements TwoFactorSettingsLayerPort, TwoFactorSettingsWriterPort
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

    public function save(array $settings): void
    {
        $stored = $this->section();

        update_site_option(self::OPTION, array_merge(is_array($stored) ? $stored : [], $settings));
    }
}
