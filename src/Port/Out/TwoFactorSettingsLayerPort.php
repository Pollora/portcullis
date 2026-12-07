<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\SettingSource;

/**
 * One of the places the second factor settings can be written in.
 */
interface TwoFactorSettingsLayerPort
{
    public function source(): SettingSource;

    /**
     * What is written there, as it is written: an array holding some of
     * `enabled`, `require_roles` and `grace_days`, or `null` for nothing.
     * Whatever else comes back is reported and ignored.
     */
    public function section(): mixed;
}
