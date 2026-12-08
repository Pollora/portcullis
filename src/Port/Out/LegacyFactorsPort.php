<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Port\Out;

use Pollora\Portcullis\Domain\Model\LegacyFactor;

/**
 * Reads the second factors kept by the Two Factor plugin. Nothing is changed.
 */
interface LegacyFactorsPort
{
    /**
     * @return list<int> Accounts the plugin may ask something of.
     */
    public function userIds(): array;

    /**
     * `null` when the plugin asks nothing of the account.
     */
    public function find(int $userId): ?LegacyFactor;
}
