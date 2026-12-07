<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;
use Pollora\Portcullis\Port\Out\SecondFactorStorePort;

/**
 * Takes the second factor of an account away.
 */
final class RemoveSecondFactor
{
    public function __construct(
        private readonly SecondFactorStorePort $factors,
        private readonly SecondFactorEventsPort $events,
    ) {}

    public function remove(int $userId, bool $byOperator = false): void
    {
        $protected = $this->factors->totpSecret($userId) !== null;

        // Also clears what a setup left half done, so it runs either way.
        $this->factors->forget($userId);

        if ($protected) {
            $this->events->disabled($userId, $byOperator);
        }
    }
}
