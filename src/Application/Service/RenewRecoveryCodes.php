<?php

declare(strict_types=1);

namespace Pollora\Portcullis\Application\Service;

use Pollora\Portcullis\Port\Out\SecondFactorEventsPort;

/**
 * Replaces the recovery codes of an account that already has a second factor.
 */
final class RenewRecoveryCodes
{
    public function __construct(
        private readonly GenerateRecoveryCodes $codes,
        private readonly SecondFactorEventsPort $events,
    ) {}

    /**
     * @return list<string> The new codes, shown this once.
     */
    public function renew(int $userId): array
    {
        $codes = $this->codes->generate($userId);
        $this->events->recoveryCodesRenewed($userId);

        return $codes;
    }
}
